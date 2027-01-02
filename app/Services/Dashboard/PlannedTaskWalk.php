<?php

namespace App\Services\Dashboard;

use App\Models\BuhTaskLog;
use App\Models\Client;
use App\Models\Service;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Обход сметных задач фирмы за окно дат.
 *
 * Логи задач создаются лениво, поэтому план месяца нельзя взять из buh_task_logs:
 * его выводят из смет, как это делает БухЗадачник. Здесь этот вывод живёт в одном
 * месте, чтобы страница руководителя и «Микромир» считали один и тот же набор
 * задач. Сам обход ничего не считает, он только отдаёт каждую задачу с её логом.
 */
final class PlannedTaskWalk
{
    /**
     * @param Collection<int, Client>     $clients  клиенты со сметой, по имени
     * @param Collection<int, BuhTaskLog> $logRows  логи без «Передана», по id
     */
    private function __construct(
        public readonly Collection $clients,
        public readonly Collection $logRows,
        private readonly Collection $services,
        private readonly Collection $logs,
        private readonly Collection $logsByMonth,
        private readonly CarbonImmutable $from,
        private readonly CarbonImmutable $to,
        private readonly CarbonImmutable $today,
        private readonly array $winners = [],
    ) {}

    /**
     * Запись проиграла другой записи того же слота (SlotLog). Это дубль, а не отдельная
     * работа: в счёт «сданных без слота в плане» её брать нельзя, иначе задача
     * засчитывается дважды.
     */
    public function isDuplicate(BuhTaskLog $log): bool
    {
        return !isset($this->winners[$log->getAttributes()['id'] ?? 0]);
    }

    /**
     * @param CarbonImmutable $from          начало окна генерации сроков
     * @param CarbonImmutable $to            конец окна
     * @param int|CarbonImmutable $logsFrom с какого года (число) или с какого месяца читать логи
     * @param ?Collection     $onlyClients   только эти клиенты (id); null = вся фирма.
     *                                       Логи тогда читаются тоже только их.
     * @param list<string>    $logColumns    какие поля логов читать. На слабом процессоре боя
     *                                       чтение 10 тысяч логов целиком шло ~2,5 с (21.11.2026)
     */
    public static function load(
        CarbonImmutable $from,
        CarbonImmutable $to,
        int|CarbonImmutable $logsFrom,
        CarbonImmutable $today,
        ?Collection $onlyClients = null,
        array $logColumns = ['*'],
    ): self {
        [$logYear, $logMonth] = is_int($logsFrom) ? [$logsFrom, 1] : [$logsFrom->year, $logsFrom->month];

        $clients = Client::query()
            ->when($onlyClients !== null, fn ($q) => $q->whereIn('id', $onlyClients))
            ->with([
                'clientStatus',
                'serviceSchedules',
                'pastSchedules',
                'estimates' => fn ($q) => $q->with(['rootItems' => fn ($q2) => $q2
                    ->whereNull('parent_id')
                    ->orderBy('sort_order'),
                ]),
            ])
            ->whereHas('estimates.rootItems', fn ($q) => $q->whereNull('parent_id'))
            ->orderBy('name')
            ->get();

        $serviceIds = $clients
            ->flatMap(fn ($c) => $c->estimates->first()?->rootItems ?? collect())
            ->pluck('service_id')->filter()->unique()->values();
        $services = $serviceIds->isNotEmpty()
            ? Service::whereIn('id', $serviceIds)->with('pastSchedules')->get()->keyBy('id')
            : collect();

        // Ключ лога это «слот» (year-month-item[-дата для weekly]). После переназначения
        // у слота могут быть логи разных исполнителей, главный выбирает SlotLog, как в
        // БухЗадачнике (до 04.12.2026 брали последний, и выполненное прежним исполнителем
        // считалось просрочкой нового). «Передана» не
        // участвует: задача засчитывается тому, кто делает её сейчас. Иначе запись
        // прежнего исполнителя, как самая свежая, выдавала бы задачу за «в работе».
        $logRows = BuhTaskLog::where(fn ($q) => $q->where('year', '>', $logYear)
                ->orWhere(fn ($q2) => $q2->where('year', $logYear)->where('month', '>=', $logMonth)))
            ->when($onlyClients !== null, fn ($q) => $q->whereIn('client_id', $clients->pluck('id')))
            ->where('status', '<>', BuhTaskLog::STATUS_HANDED)
            ->orderBy('id')
            ->get($logColumns);

        // Ключи из сырых полей одним проходом: чтение через $l->year идёт магией модели,
        // на 4 тысячах логов два keyBy стоили 33 мс локально (01.12.2026). Дату срока тоже
        // берём сырой, MySQL и PostgreSQL отдают её как «Y-m-d».
        //
        // Второй, свободный индекс: у части помесячных логов срок всё-таки проставлен,
        // и точный ключ по ним не сходится, закрытая задача выглядела незакрытой.
        // Для недельных им пользоваться нельзя: там дата и есть различитель вхождений.
        // При совпадении ключа остаётся главный по SlotLog; сравнение идёт только на дублях.
        $logs        = [];
        $logsByMonth = [];
        foreach ($logRows as $l) {
            $a     = $l->getAttributes();
            $month = $a['year'] . '-' . $a['month'] . '-' . $a['estimate_item_id'];
            $due   = $a['due_date'] ?? null;
            $key   = $month . ($due ? '-' . substr((string) $due, 0, 10) : '');

            if (!isset($logs[$key]) || SlotLog::better($l, $logs[$key])) {
                $logs[$key] = $l;
            }
            if (!isset($logsByMonth[$month]) || SlotLog::better($l, $logsByMonth[$month])) {
                $logsByMonth[$month] = $l;
            }
        }
        // Победители хоть одного из двух индексов; остальные записи это дубли слота
        $winners = [];
        foreach ($logs as $l) {
            $winners[$l->getAttributes()['id']] = true;
        }
        foreach ($logsByMonth as $l) {
            $winners[$l->getAttributes()['id']] = true;
        }

        $logs        = collect($logs);
        $logsByMonth = collect($logsByMonth);

        return new self($clients, $logRows, $services, $logs, $logsByMonth, $from, $to, $today, $winners);
    }

    /**
     * Отдаёт каждую сметную задачу окна в $fn(PlannedTask). Клиенты идут по имени,
     * позиции в порядке сметы, вхождения по сроку.
     */
    public function each(callable $fn): void
    {
        foreach ($this->clients as $client) {
            $this->walkClient($client, $fn);
        }
    }

    private function walkClient(Client $client, callable $fn): void
    {
        $items = $client->estimates->first()?->rootItems ?? collect();
        if ($items->isEmpty()) {
            return;
        }

        [$clientFrom, $clientTo] = $this->clientWindow($client);
        $overrides = $client->serviceSchedules->keyBy('service_id');
        $past      = $client->pastSchedules->groupBy('service_id');

        foreach ($items as $item) {
            $assigneeId = (int) ($item->assignee_id ?? $client->responsible_employee_id);

            // Своя граница позиции: БП, добавленный в смету в середине месяца,
            // начинает работать со следующего. У позиций, заведённых до появления
            // границы, и у разовых доп. услуг она пуста, окно остаётся клиентским.
            $itemFrom = $clientFrom;
            if ($itemStart = $item->tasksStartFrom()) {
                $itemFrom = $itemStart->gt($itemFrom) ? $itemStart : $itemFrom;
            }

            // Верхняя граница позиции: закрытый БП после своей даты задач не даёт.
            // Дальше конца обслуживания клиента она в любом случае не уходит.
            $itemTo = $clientTo;
            if ($closedAt = $item->tasksEndAt()) {
                $itemTo = $closedAt->lt($itemTo) ? $closedAt : $itemTo;
            }

            $service  = $item->service_id ? $this->services->get($item->service_id) : null;
            $override = $service ? $overrides->get($item->service_id) : null;
            $itemPast = $service ? $past->get($item->service_id) : null;

            // Экземпляры задачи: [год, месяц, срок|null, kind|null]
            $occurrences = [];
            if ($service) {
                // Рабочий период самого БП, как в БухЗадачнике: архивный не даёт задач после
                // месяца архивации, вернувшийся до месяца возврата. Без этого за простой БП
                // копилась просрочка, которой на экране задач нет (04.12.2026).
                [$bpFrom, $bpTo] = $service->workPeriod();
                $bpStart = $bpFrom && $bpFrom->gt($itemFrom) ? $bpFrom : $itemFrom;
                $bpEnd   = $bpTo && $bpTo->lt($itemTo) ? $bpTo : $itemTo;
                foreach ($bpEnd->lt($bpStart) ? [] : $service->duesForClient($override, $itemPast, $bpStart, $bpEnd) as [$due, $kind]) {
                    $occurrences[] = [$due->year, $due->month, $due, $kind];
                }
            }

            $monthStart = $this->today->startOfMonth();
            $unplanned  = empty($service?->scheduleForClientOn($override, $itemPast, $monthStart)['periodicity']);
            if ($unplanned && $monthStart->gte($itemFrom) && $monthStart->lte($itemTo)) {
                // Позиции без расписания дают задачу текущего месяца (как в задачнике),
                // но не в холостой месяц только что заведённой сметы
                $dueDay = $item->due_day ? min((int) $item->due_day, $this->today->daysInMonth) : null;
                $occurrences[] = [
                    $this->today->year,
                    $this->today->month,
                    $dueDay ? $monthStart->addDays($dueDay - 1) : null,
                    null,
                ];
            }

            foreach ($occurrences as [$year, $month, $due, $kind]) {
                $slotKey = ($kind === 'weekly' && $due) ? '-' . $due->toDateString() : '';
                $log     = $this->logs->get($year . '-' . $month . '-' . $item->id . $slotKey);

                if (!$log && $kind !== 'weekly') {
                    $log = $this->logsByMonth->get($year . '-' . $month . '-' . $item->id);
                }

                $fn(new PlannedTask($client, $item, $assigneeId, $year, $month, $due, $log));
            }
        }
    }

    /**
     * Окно клиента: те же границы, что в BuhTasksController. Экраны обязаны
     * показывать один и тот же набор задач.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function clientWindow(Client $client): array
    {
        $estimate = $client->estimates->first();

        // Не генерируем даты раньше старта обслуживания клиента и раньше начала
        // генерации по смете (месяц её создания холостой).
        $from = $this->from;
        if ($client->service_start_date) {
            $serviceStart = CarbonImmutable::parse($client->service_start_date)->startOfDay();
            if ($serviceStart->gt($from)) {
                $from = $serviceStart;
            }
        }
        if ($estimate && $estimate->tasksStartFrom()->gt($from)) {
            $from = $estimate->tasksStartFrom();
        }

        // Возврат после перерыва: за месяцы простоя задач нет. Без этой границы
        // приостановленный клиент продолжал давать план, и он оседал на том, за
        // кем клиент числится, в том числе на уволенном.
        if ($resumedFrom = $client->tasksStartFrom()) {
            if ($resumedFrom->gt($from)) {
                $from = $resumedFrom;
            }
        }

        // Верхняя граница это конец обслуживания, если он назначен.
        $to = $this->to;
        if ($serviceEnd = $client->serviceEndsAt()) {
            if ($serviceEnd->lt($to)) {
                $to = $serviceEnd;
            }
        }

        return [$from, $to];
    }
}
