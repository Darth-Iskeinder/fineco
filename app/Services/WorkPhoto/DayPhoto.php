<?php

namespace App\Services\WorkPhoto;

use App\Models\BuhAdhocTask;
use App\Models\BuhTaskLog;
use App\Models\Employee;
use App\Models\WorkClockSegment;
use App\Models\WorkGapLabel;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * «Фото рабочего дня», один день одного человека: сколько записано таймером, с какого до
 * какого часа, сколько между ними не записано, и по каким задачам.
 *
 * Источник только отрезки таймера (work_clock_segments, пишутся с 28.11.2026). Плюс идущий
 * сейчас таймер: его отрезка ещё нет, он появится при паузе.
 *
 * Правила (01.12.2026):
 *  - день по Бишкеку, отрезок через полночь делится между днями;
 *  - таймер, остановленный системой (20:00, 03:00), в «Записано» не идёт: человек его забыл,
 *    это не работа. Показываем отдельно;
 *  - сброшенное время (reset_at) считаем: эти минуты человек правда работал;
 *  - «Не учтено» это промежуток между первым стартом и последней остановкой, где таймер не
 *    шёл. Пробел в записи, а не нарушение.
 *
 * Производительность: не больше трёх запросов, сколько бы ни было отрезков и людей. Отрезки
 * дня по индексу (tenant_id, employee_id, started_at) или, для всей фирмы, (tenant_id,
 * started_at), затем плановые и внеплановые задачи со
 * своими клиентами и группами БП, каждые одним запросом. Идущий таймер ищется в тех же двух
 * запросах. Лента и полоса (DayFeed) считаются из загруженного, в базу не ходят.
 */
class DayPhoto
{
    public const TIMEZONE = 'Asia/Bishkek';

    /** С этого дня пишутся отрезки, раньше смотреть нечего. */
    public const FIRST_DAY = '2026-11-28';

    /** Причина у идущего сейчас таймера. В базе такой нет, отрезок ещё не записан. */
    public const RUNNING = 'running';

    public function __construct(private readonly CarbonImmutable $now)
    {
    }

    /**
     * @param CarbonImmutable $day любой момент нужного дня, по Бишкеку
     */
    public function build(Employee $employee, CarbonImmutable $day): array
    {
        $from = self::dayStart($day);

        $id = (int) $employee->id;

        return $this->day($this->load([$id], $from)[$id] ?? [], $from, $this->labels([$id], $from)[$id] ?? [],
            WorkNorm::forDay($from, $this->now, WorkNorm::employment($employee)));
    }

    /** Полночь дня по Бишкеку. */
    public static function dayStart(CarbonImmutable $day): CarbonImmutable
    {
        return $day->setTimezone(self::TIMEZONE)->startOfDay();
    }

    /**
     * Итог и лента дня одного человека из его отрезков (см. load), подписей пробелов (labels)
     * и нормы дня (WorkNorm::forDay).
     */
    public function day(array $pieces, CarbonImmutable $from, array $labels = [], int $norm = 0): array
    {
        $sum = $this->summarize($pieces, $from, labels: $labels, norm: $norm);

        return $sum + (new DayFeed($pieces, $from->getTimestamp(), labels: $labels, frame: $sum['frame']))->build();
    }

    /**
     * Подписи пробелов за [from, to) по людям, одним запросом (этап 4).
     *
     * @param int[]|null $employeeIds чьи; null значит вся фирма
     * @return array<int, array<int, array{start: int, end: int, label: string}>>
     */
    public function labels(?array $employeeIds, CarbonImmutable $from, ?CarbonImmutable $to = null): array
    {
        if ($employeeIds === []) {
            return [];
        }

        $to ??= $from->addDay();
        $out  = [];

        $rows = WorkGapLabel::query()
            ->when($employeeIds !== null, fn ($q) => $q->whereIn('employee_id', $employeeIds))
            ->where('started_at', '<', $to->utc())
            ->where('ended_at', '>', $from->utc())
            ->toBase()
            ->get(['employee_id', 'started_at', 'ended_at', 'label']);

        foreach ($rows as $r) {
            $out[(int) $r->employee_id][] = ['start' => self::utc($r->started_at), 'end' => self::utc($r->ended_at), 'label' => $r->label];
        }

        return $out;
    }

    /**
     * Отрезки дня, обрезанные по его границам, с задачей у каждого, по людям.
     *
     * Три запроса на любое число людей: отрезки дня, плановые задачи, внеплановые. Идущие
     * таймеры этих людей ищутся в тех же двух запросах по задачам.
     *
     * @param int[]|null $employeeIds чьи; null значит вся фирма
     * @param CarbonImmutable|null $to до какой полуночи (не включая); без него один день.
     *                                 Неделя и месяц (этап 3а) грузятся так же, одним разом
     * @return array<int, array> сотрудник => отрезки
     */
    public function load(?array $employeeIds, CarbonImmutable $from, ?CarbonImmutable $to = null): array
    {
        $to    ??= $from->addDay();
        $fromTs  = $from->getTimestamp();
        $toTs    = $to->getTimestamp();
        $isToday = $this->now->getTimestamp() >= $fromTs && $this->now->getTimestamp() < $toTs; // сегодня внутри

        if ($employeeIds === []) {
            return [];
        }

        // Нижняя граница по началу держит поиск в индексе. Отрезок длиннее суток невозможен:
        // ночная команда останавливает всё, что идёт дольше.
        $segments = WorkClockSegment::query()
            ->when($employeeIds !== null, fn ($q) => $q->whereIn('employee_id', $employeeIds))
            ->where('started_at', '>=', $from->utc()->subDay())
            ->where('started_at', '<', $to->utc())
            ->where('ended_at', '>', $from->utc())
            ->orderBy('started_at')
            ->toBase() // без моделей и Carbon на каждую строку: на сотнях отрезков это заметно
            ->get(['employee_id', 'task_type', 'task_id', 'started_at', 'ended_at', 'end_reason']);

        // Один проход: время в метки и номера задач по типам. На тысячах отрезков (экран
        // команды) коллекции и strtotime заметно медленнее
        $ids  = [WorkClockSegment::TYPE_PLANNED => [], WorkClockSegment::TYPE_ADHOC => []];
        $rows = [];
        foreach ($segments as $s) {
            $ids[$s->task_type][$s->task_id] = true;
            $rows[] = [$s, self::utc($s->started_at), self::utc($s->ended_at)];
        }

        $tasks = $this->plannedTasks(array_keys($ids[WorkClockSegment::TYPE_PLANNED]), $employeeIds, $isToday)
            ->concat($this->adhocTasks(array_keys($ids[WorkClockSegment::TYPE_ADHOC]), $employeeIds, $isToday))
            ->keyBy('key');

        $gone = fn (string $key) => ['key' => $key, 'name' => 'Задача удалена', 'client' => null, 'url' => null, 'group' => null, 'adhoc' => false];

        $byEmployee = [];
        foreach ($rows as [$s, $started, $ended]) {
            $start = max($started, $fromTs);
            $end   = min($ended, $toTs);

            if ($end > $start) {
                $key = $s->task_type . '-' . $s->task_id;
                $byEmployee[(int) $s->employee_id][] = ['key' => $key, 'start' => $start, 'end' => $end,
                    'reason' => $s->end_reason, 'task' => $tasks[$key] ?? $gone($key)];
            }
        }

        // Идущий таймер дорисовываем до текущей минуты. Он у того, у кого задача сейчас
        if ($isToday) {
            foreach ($tasks as $task) {
                $who = $task['employee_id'];

                if ($task['running_since'] === null || ($employeeIds !== null && !in_array($who, $employeeIds, true))) {
                    continue;
                }

                $start = max($task['running_since'], $fromTs);
                $end   = $this->now->getTimestamp();

                if ($end > $start) {
                    $byEmployee[$who][] = ['key' => $task['key'], 'start' => $start, 'end' => $end,
                        'reason' => self::RUNNING, 'task' => $task];
                }
            }
        }

        return $byEmployee;
    }

    /**
     * «2026-11-30 03:00:00» из базы в метку времени. В базе UTC без пояса (app.timezone = UTC),
     * формат один у MySQL и PostgreSQL. Дробные секунды, если появятся, отбрасываются.
     */
    private static function utc(string $value): int
    {
        return gmmktime((int) substr($value, 11, 2), (int) substr($value, 14, 2), (int) substr($value, 17, 2),
            (int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4));
    }

    /**
     * Итог дня из обрезанных отрезков. $withRows: разбивка по задачам, экрану команды не нужна.
     * $labels: подписи пробелов. Подписанное время уходит из «Не учтено» в «Прочую работу»
     * или «Обед» (этап 4).
     *
     * «Не учтено» с 01.12.2026 = норма дня − таймер − прочая работа, не меньше нуля (решение
     * Искендера). Раньше это были пробелы между первым стартом и последней остановкой, и тот,
     * кто включил таймер один раз на три часа, выглядел «всё учтено». Обед норму не трогает:
     * 8 часов уже без обеда. Пробелы в ленте считаются в рамке рабочего дня 9:00–18:00
     * (сегодня до текущей минуты), раздвинутой, если работали раньше или позже: так пробел
     * утром до первого старта тоже виден и его можно подписать.
     */
    public function summarize(array $pieces, CarbonImmutable $from, bool $withRows = true, array $labels = [], int $norm = 0): array
    {
        $worked  = array_values(array_filter($pieces, fn ($p) => $p['reason'] !== WorkClockSegment::END_AUTO_STOP));
        $stopped = array_values(array_filter($pieces, fn ($p) => $p['reason'] === WorkClockSegment::END_AUTO_STOP));

        $recorded = $this->unionSeconds($worked);

        // Рамка дня: первый старт и последний настоящий конец. У забытого таймера конец
        // поставила система, поэтому в рамку идёт только его начало.
        $starts = array_column($pieces, 'start');
        $ends   = array_merge(array_column($worked, 'end'), array_column($stopped, 'start'));

        $first = $starts ? min($starts) : null;
        $last  = $ends ? max($ends) : null;

        $rows = [];
        foreach ($withRows ? $pieces : [] as $p) {
            $row = $rows[$p['key']] ?? [
                'task'     => $p['task'],
                'seconds'  => 0,
                'stopped'  => 0,
                'visits'   => 0,
                'running'  => false,
                'first'    => $p['start'],
                'last_end' => null,
            ];

            $row['visits']++;
            $row['first'] = min($row['first'], $p['start']);

            if ($p['reason'] === WorkClockSegment::END_AUTO_STOP) {
                $row['stopped'] += $p['end'] - $p['start'];
            } else {
                $row['seconds'] += $p['end'] - $p['start'];
                $row['last_end'] = max($row['last_end'] ?? 0, $p['end']);
            }

            $row['running'] = $row['running'] || $p['reason'] === self::RUNNING;
            $row['reason']  = $p['reason'];
            $rows[$p['key']] = $row;
        }

        usort($rows, fn ($a, $b) => [$b['seconds'], $a['first']] <=> [$a['seconds'], $b['first']]);

        $at = fn (?int $ts) => $ts === null ? null : CarbonImmutable::createFromTimestamp($ts, self::TIMEZONE);

        // Пробелы в рамке дня и чем из них подписано
        $frame  = $this->frame($from, $norm, $first, $last);
        $gaps   = $frame !== null ? self::gaps($worked, $frame[0], $frame[1]) : [];
        $signed = self::signed($gaps, $labels);

        return [
            'day'          => $from,
            'recorded'     => $recorded,
            'first'        => $at($first),
            'last'         => $at($last),
            'frame'        => $frame,
            'norm'         => $norm,
            'unrecorded'   => max(0, $norm - $recorded - $signed['other']),
            'other'        => $signed['other'],
            'lunch'        => $signed['lunch'],
            'stopped'      => array_sum(array_map(fn ($p) => $p['end'] - $p['start'], $stopped)),
            'stoppedCount' => count($stopped),
            'running'      => (bool) array_filter($pieces, fn ($p) => $p['reason'] === self::RUNNING),
            'rows'         => array_map(fn ($r) => $r + ['firstAt' => $at($r['first'])], $rows),
        ];
    }

    /**
     * Рамка дня для пробелов: [с, до] метками времени. Это рабочее окно 9:00–18:00 (сегодня до
     * текущей минуты), и работа раньше или позже его не раздвигает. В выходной и без нормы
     * только та часть окна, что между первым стартом и последней остановкой.
     *
     * До 03.12.2026 рамка раздвигалась до работы. Динара (Fineco) поработала в 00:12, и день
     * начался с полуночи: в ленте встала дыра «Не учтено 00:26–12:35», и её можно было
     * подписать «Другое», получив 12 часов прочей работы. Работа вне окна по-прежнему видна и
     * идёт в «Записано», а пустое время вне окна считается личным.
     *
     * @return array{0: int, 1: int}|null null, если пробелам негде быть
     */
    public function frame(CarbonImmutable $from, int $norm, ?int $first, ?int $last): ?array
    {
        $lo = $from->getTimestamp() + WorkNorm::FROM_HOUR * 3600;
        $hi = min($from->getTimestamp() + WorkNorm::TO_HOUR * 3600, $this->now->getTimestamp());

        if ($norm === 0) {
            if ($first === null) {
                return null;
            }

            $lo = max($lo, $first);
            $hi = min($hi, $last);
        }

        return $hi > $lo ? [$lo, $hi] : null;
    }

    /**
     * Пробелы между отрезками внутри рамки [first, last]: где таймер не шёл.
     *
     * @return array<int, array{0: int, 1: int}>
     */
    public static function gaps(array $pieces, int $first, int $last): array
    {
        usort($pieces, fn ($a, $b) => $a['start'] <=> $b['start']);

        $gaps   = [];
        $cursor = $first;

        foreach ($pieces as $p) {
            $start = max($p['start'], $first);
            $end   = min($p['end'], $last);

            if ($start > $cursor) {
                $gaps[] = [$cursor, $start];
            }

            $cursor = max($cursor, $end);
        }

        if ($last > $cursor) {
            $gaps[] = [$cursor, $last];
        }

        return $gaps;
    }

    /**
     * Сколько из пробелов подписано: обед отдельно, остальное «Прочая работа». Считается
     * пересечение подписи с пробелом: если позже в пробел лёг отрезок, подпись его не задвоит.
     *
     * @return array{other: int, lunch: int}
     */
    public static function signed(array $gaps, array $labels): array
    {
        $out = ['other' => 0, 'lunch' => 0];

        foreach ($labels as $l) {
            $kind = WorkGapLabel::isLunch($l['label']) ? 'lunch' : 'other';

            foreach ($gaps as [$a, $b]) {
                $overlap = min($b, $l['end']) - max($a, $l['start']);

                if ($overlap > 0) {
                    $out[$kind] += $overlap;
                }
            }
        }

        return $out;
    }

    /**
     * Длина объединения отрезков, по желанию внутри рамки. Два таймера сразу запустить
     * нельзя, но старые данные и гонки бывают: одну минуту не считаем дважды.
     */
    private function unionSeconds(array $pieces, ?int $min = null, ?int $max = null): int
    {
        usort($pieces, fn ($a, $b) => $a['start'] <=> $b['start']);

        $total = 0;
        $edge  = null;

        foreach ($pieces as $p) {
            $start = $min === null ? $p['start'] : max($p['start'], $min);
            $end   = $max === null ? $p['end'] : min($p['end'], $max);

            if ($edge !== null) {
                $start = max($start, $edge);
            }

            if ($end > $start) {
                $total += $end - $start;
            }

            $edge = max($edge ?? $end, $end);
        }

        return $total;
    }

    /** Плановые задачи дня и идущая сейчас, одним запросом вместе с клиентом, названием и группой БП. */
    private function plannedTasks(array $ids, ?array $employeeIds, bool $withRunning): Collection
    {
        if (!$ids && !$withRunning) {
            return collect();
        }

        return BuhTaskLog::query()
            ->leftJoin('estimate_items', 'estimate_items.id', '=', 'buh_task_logs.estimate_item_id')
            ->leftJoin('services', 'services.id', '=', 'estimate_items.service_id')
            ->leftJoin('clients', 'clients.id', '=', 'buh_task_logs.client_id')
            ->where(function ($q) use ($ids, $employeeIds, $withRunning) {
                $q->whereIn('buh_task_logs.id', $ids ?: [0]);

                if ($withRunning) {
                    $q->orWhere(fn ($r) => $r->where('buh_task_logs.status', 'running')
                        ->when($employeeIds !== null, fn ($w) => $w->whereIn('buh_task_logs.employee_id', $employeeIds)));
                }
            })
            ->toBase()
            ->get([
                'buh_task_logs.id', 'buh_task_logs.status', 'buh_task_logs.resumed_at',
                'buh_task_logs.employee_id', 'estimate_items.name as task_name', 'clients.name as client_name',
                'services.service_group',
            ])
            ->map(fn ($t) => $this->task(WorkClockSegment::TYPE_PLANNED, $t, $t->task_name ?? 'Задача'));
    }

    /** Внеплановые задачи дня и идущая сейчас, одним запросом вместе с клиентом и группой БП. */
    private function adhocTasks(array $ids, ?array $employeeIds, bool $withRunning): Collection
    {
        if (!$ids && !$withRunning) {
            return collect();
        }

        return BuhAdhocTask::query()
            ->leftJoin('services', 'services.id', '=', 'buh_adhoc_tasks.service_id')
            ->leftJoin('clients', 'clients.id', '=', 'buh_adhoc_tasks.client_id')
            ->where(function ($q) use ($ids, $employeeIds, $withRunning) {
                $q->whereIn('buh_adhoc_tasks.id', $ids ?: [0]);

                if ($withRunning) {
                    $q->orWhere(fn ($r) => $r->where('buh_adhoc_tasks.status', 'running')
                        ->when($employeeIds !== null, fn ($w) => $w->whereIn('buh_adhoc_tasks.employee_id', $employeeIds)));
                }
            })
            ->toBase()
            ->get([
                'buh_adhoc_tasks.id', 'buh_adhoc_tasks.status', 'buh_adhoc_tasks.resumed_at',
                'buh_adhoc_tasks.employee_id', 'buh_adhoc_tasks.name as task_name', 'clients.name as client_name',
                'services.service_group',
            ])
            ->map(fn ($t) => $this->task(WorkClockSegment::TYPE_ADHOC, $t, $t->task_name ?? 'Задача'));
    }

    private function task(string $type, object $t, string $name): array
    {
        $running = $t->status === 'running' && $t->resumed_at;

        return [
            'key'           => $type . '-' . $t->id,
            'name'          => $name,
            'client'        => $t->client_name,
            'url'           => route('buhtasks.index', ['open' => $type . '-' . $t->id]),
            'group'         => $t->service_group,
            'adhoc'         => $type === WorkClockSegment::TYPE_ADHOC,
            'employee_id'   => (int) $t->employee_id,
            'running_since' => $running ? CarbonImmutable::parse($t->resumed_at, 'UTC')->getTimestamp() : null,
        ];
    }
}
