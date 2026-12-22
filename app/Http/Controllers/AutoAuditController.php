<?php

namespace App\Http\Controllers;

use App\Jobs\RunAutoAuditJob;
use App\Models\AutoAuditFinding;
use App\Models\AutoAuditFindingMessage;
use App\Models\AutoAuditResult;
use App\Models\Client;
use App\Models\Tenant;
use App\Services\AutoAudit\AutoAuditQuestions;
use App\Services\AutoAudit\AutoAuditRunner;
use App\Services\AutoAudit\SourceDocumentLinks;
use App\Support\Impersonation;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

/**
 * Страница автоаудита: одна таблица за выбранный отчётный период.
 *
 * Видят её владелец системы, зашедший в фирму, и руководитель фирмы, если фирме её
 * открыли (флаг autoaudit:access). Открываем по одной фирме: ложное красное подорвало бы
 * доверие к проверке с первого дня. Всем остальным страница отвечает 404, как будто её нет.
 *
 * Фильтров четыре, все в адресе страницы и работают вместе:
 *   - отчётный период, то есть период, за который составлены документы, а не месяц
 *     задачи. Есть пункт «Все периоды» (03.12.2026): так видно разом всё, что не
 *     сошлось, без перебора месяцев и кварталов. По умолчанию (15.12.2026) вид
 *     «Требуют внимания»: все периоды, но только ATTENTION_OUTCOMES и без принятых
 *     руководителем. Совпавшее и принятое смотреть снова и снова незачем, а отбор по
 *     статусу в базе ещё и не тащит в память тысячи строк «Совпало»;
 *   - проверка. По умолчанию все;
 *   - клиент (client, 15.12.2026): сюда ведёт карточка «Закрытия месяца». В интерфейсе
 *     его не выбирают, только снимают;
 *   - статус. По умолчанию все.
 *
 * Таблица выводится по PER_PAGE строк (03.12.2026). Плитки и «Без ответа» считаются по
 * всем строкам фильтра, рисуется только страница: на замере дорогой была вёрстка, а не
 * загрузка (8 600 строк за все периоды: 15,8 с на ноутбуке, на бою в 12 раз дольше).
 * Параметр row открывает страницу, где лежит эта строка: на него ведёт карточка клиента.
 *
 * Запустить проверку со страницы нельзя: прогон идёт только командой `autoaudit:run`,
 * ночью по крону или руками в терминале. Пока он идёт, страница показывает это и сама
 * обновляется.
 *
 * Находки (см. AutoAuditFinding): у проблемных строк колонка «Ответ» с перепиской и
 * кнопками «Принять» и «Не принято», и фильтр «Без ответа». Руководителю это видно, только
 * когда фирме включили флаг autoaudit:access --findings-on, вендору всегда.
 */
class AutoAuditController extends Controller
{
    /**
     * «Идёт» дольше этого не бывает. Значит, процесс умер, не записав итог (его, например,
     * убили в терминале), и плашка «идёт проверка» висеть дальше не должна.
     */
    private const STALE_MINUTES = 15;

    /**
     * Ночной прогон раз в сутки. Если удачного не было дольше этого, крон, похоже, не
     * сработал: сам по себе такой сбой ничем не виден, страница просто стоит на старом.
     */
    private const NIGHTLY_LATE_HOURS = 36;

    /** Строк таблицы на одной странице. */
    public const PER_PAGE = 100;

    /** Значение фильтра периода «Все периоды». */
    public const ALL_PERIODS = 'all';

    /** Значение фильтра периода «Требуют внимания»: открывается по умолчанию. */
    public const ATTENTION = 'attention';

    public function index(Request $request): View
    {
        $this->allowedOnly();

        $periods = $this->periodOptions();
        $period  = $this->chosenPeriod($request, $periods);

        $attention  = $period === self::ATTENTION;
        $allPeriods = $attention || $period === self::ALL_PERIODS;

        $rule = $request->query('rule');

        if (!is_string($rule) || !ctype_digit($rule) || !isset(AutoAuditRunner::RULES[(int) $rule])) {
            $rule = null;
        }

        $status = $request->query('status');

        if (!is_string($status) || !isset(AutoAuditResult::LABELS[$status])) {
            $status = null;
        }

        // Один клиент: сюда ведёт карточка «Закрытия месяца», когда вопросов у клиента несколько.
        $client = ctype_digit((string) $request->query('client')) ? (int) $request->query('client') : null;

        $inPeriodAndRule = $this->inPeriod($period)
            ->filter(fn (AutoAuditResult $r) => $client === null || $r->client_id === $client)
            // «Нет документа» бывает общим для нескольких проверок: строка видна под каждой.
            ->filter(fn (AutoAuditResult $r) => $rule === null || in_array((int) $rule, $r->ruleNumbers(), true));

        $showFindings = $this->findingsVisible();

        // Ключ строки (по нему ищется находка) считаем один раз и только там, где находка
        // бывает: у «Совпало», скана и прочих её нет, а таких строк большинство. Ключ не
        // дешёвый, в нём разбор списка файлов, а нужен он в трёх местах ниже.
        $keys = $showFindings
            ? $inPeriodAndRule
                ->filter(fn (AutoAuditResult $r) => in_array($r->outcome, AutoAuditResult::FINDING_OUTCOMES, true))
                ->mapWithKeys(fn (AutoAuditResult $r) => [$r->id => $r->key()])
                ->all()
            : [];
        $findings = $this->openFindings($keys);

        if ($attention) {
            // Принятое руководителем уходит из вида целиком, и из плиток тоже: решение по
            // нему уже есть. Состояние считается по переписке, поэтому отсев здесь, а не в базе.
            $inPeriodAndRule = $inPeriodAndRule
                ->reject(fn (AutoAuditResult $r) => ($findings[$keys[$r->id] ?? ''] ?? null)?->state($r) === AutoAuditFinding::ACCEPTED)
                ->values();
        }

        $awaiting = function (AutoAuditResult $r) use ($keys, $findings): bool {
            $finding = $findings[$keys[$r->id] ?? ''] ?? null;

            return $finding !== null && $finding->awaitsAnswer($r);
        };

        // Фильтр «Без ответа» работает вместе с остальными, но только там, где находки видны.
        $unanswered = $showFindings && $request->query('answer') === 'none';

        $results = $inPeriodAndRule
            ->filter(fn (AutoAuditResult $r) => $status === null || $r->outcome === $status)
            ->filter(fn (AutoAuditResult $r) => !$unanswered || $awaiting($r))
            ->values();

        // Ключ сортировки считаем один раз на строку, а не в каждом сравнении: в нём даты,
        // и каждое чтение даты собирает новый объект. На 8 600 строках за все периоды
        // сравнений сотни тысяч, и сортировка одна занимала больше 10 секунд.
        $sortKeys = $results->map(fn (AutoAuditResult $r) => $this->sortKey($r, $allPeriods))->all();
        $results  = $results->sortBy(fn (AutoAuditResult $r, int $i) => $sortKeys[$i])->values();

        $page = $this->paginate($results, $request);

        $state     = $this->state();
        $checkedAt = AutoAuditResult::checkedAt();

        return view('auto-audit.index', [
            'results'       => $page,
            'links'         => SourceDocumentLinks::for($page->items()),
            // Строка, на которую пришли из карточки клиента: её подсвечиваем.
            'highlight'     => ctype_digit((string) $request->query('row')) ? (int) $request->query('row') : null,
            'periods'       => $periods,
            'period'        => $period,
            'allPeriods'    => self::ALL_PERIODS,
            'attention'     => self::ATTENTION,
            // В «Требуют внимания» плитки только его статусов: у прочих там всегда ноль.
            'tileOutcomes'  => $attention ? AutoAuditResult::ATTENTION_OUTCOMES : array_keys(AutoAuditResult::LABELS),
            'rule'          => $rule,
            'status'        => $status,
            'client'        => $client === null ? null : Client::withTrashed()->find($client, ['id', 'name']),
            // Счётчики без фильтра статуса: иначе при выборе одного статуса остальные обнулятся.
            'counts'        => $inPeriodAndRule->countBy('outcome'),
            // Прогон сдвигает время обновления у каждой действующей строки, даже если итог
            // не поменялся. Время создания тут не годится: строка живёт много прогонов.
            'checkedAt'     => $checkedAt,
            // Только вендору: крон на сервере чинит он, руководителю это ничего не скажет.
            'nightlyLate'   => Impersonation::isActive() ? $this->nightlyLate($state, $checkedAt) : null,
            'state'         => $state,
            'running'       => $this->isRunning($state),
            'vendor'        => Impersonation::isActive(),
            'openToManager' => (bool) Tenant::find(TenantContext::id())?->autoAuditEnabled(),
            // Подсказки со счетами этой фирмы: у неё они могут быть свои.
            'ruleHints'     => self::ruleHints(),
            'showFindings'  => $showFindings,
            'findings'      => $findings,
            'unanswered'    => $unanswered,
            // Без фильтра статуса, как плитки: число не должно зависеть от выбранной плитки.
            'awaitingCount' => $inPeriodAndRule->filter($awaiting)->count(),
        ]);
    }

    /**
     * Периоды для списка, свежие сверху: ключ => подпись. Список берём из базы, а строки
     * только выбранного: история растёт с каждым месяцем. Везде только действующие
     * строки, история лежит в той же таблице.
     *
     * @return array<string, string>
     */
    private function periodOptions(): array
    {
        return AutoAuditResult::current()
            ->select(['period_from', 'period_to'])
            ->distinct()
            ->get()
            ->sortByDesc(fn (AutoAuditResult $r) => [$r->period_to?->timestamp, $r->period_from?->timestamp])
            ->mapWithKeys(fn (AutoAuditResult $r) => [$r->periodKey() => $r->periodLabel()])
            ->all();
    }

    /**
     * Период из адреса. Нет его или мусор: «Требуют внимания». Проверок ещё не было: null,
     * показывать нечего.
     *
     * @param array<string, string> $periods
     */
    private function chosenPeriod(Request $request, array $periods): ?string
    {
        $period = $request->query('period');

        if (is_string($period) && (in_array($period, [self::ALL_PERIODS, self::ATTENTION], true) || array_key_exists($period, $periods))) {
            return $period;
        }

        return $periods ? self::ATTENTION : null;
    }

    /** Руководитель принял объяснение: строка становится «Объяснено», пока итог тот же. */
    public function accept(Request $request, AutoAuditFinding $finding): RedirectResponse
    {
        return $this->decide($request, $finding, AutoAuditFindingMessage::ACCEPTED, null);
    }

    /** Руководитель не принял ответ: комментарий обязателен, находка снова ждёт бухгалтера. */
    public function reject(Request $request, AutoAuditFinding $finding): RedirectResponse
    {
        $data = $request->validate(
            ['body' => ['required', 'string', 'max:2000']],
            ['body.required' => 'Напишите, что не так с ответом'],
        );

        return $this->decide($request, $finding, AutoAuditFindingMessage::REJECTED, trim($data['body']));
    }

    /**
     * Записать решение руководителя по находке.
     *
     * Страница присылает id строки, которую человек видел. Если с тех пор прошёл прогон и
     * итог сменился, решение относилось бы к другому, и мы его не пишем, а просим обновить.
     */
    private function decide(Request $request, AutoAuditFinding $finding, string $kind, ?string $body): RedirectResponse
    {
        $this->decidersOnly();

        $result = AutoAuditResult::current()->find((int) $request->input('result_id'));

        if (
            $finding->closed_at !== null
            || $result === null
            || $result->key() !== $finding->key
            || !in_array($result->outcome, AutoAuditResult::FINDING_OUTCOMES, true)
        ) {
            return back()->with('error', 'После вашего входа на страницу прошла проверка и строка изменилась. Обновите страницу и посмотрите ещё раз');
        }

        $finding->addMessage([
            'result_id'   => $result->id,
            'employee_id' => auth('employee')->id(),
            'by_vendor'   => Impersonation::isActive(),
            'kind'        => $kind,
            'body'        => $body,
        ]);

        return back()->with('success', $kind === AutoAuditFindingMessage::ACCEPTED ? 'Принято' : 'Отправлено бухгалтеру');
    }

    /**
     * Открытые находки по ключам строк, по ключу строки. Переписка подгружается сразу: по
     * ней считается состояние каждой строки.
     *
     * @param array<int, string> $keys
     * @return array<string, AutoAuditFinding>
     */
    private function openFindings(array $keys): array
    {
        $keys = array_values(array_unique($keys));

        if (!$keys) {
            return [];
        }

        return AutoAuditFinding::open()
            ->whereIn('key', $keys)
            ->with('messages.employee:id,full_name')
            ->orderBy('id')
            ->get()
            // Если открытых с одним ключом вдруг две, прогон закроет младшую. До тех пор
            // показываем старшую: у неё переписка.
            ->reverse()
            ->keyBy('key')
            ->all();
    }

    /** Видны ли находки: вендору всегда, руководителю по флагу фирмы. */
    private function findingsVisible(): bool
    {
        return AutoAuditQuestions::enabled();
    }

    /** Решать по находкам могут только руководитель (при включённом флаге) и вендор. */
    private function decidersOnly(): void
    {
        $this->allowedOnly();

        abort_unless($this->findingsVisible(), 404);
    }

    /**
     * Строки одного периода. Ключ «2026-07-01..2026-07-31»; у строки с неразобранным
     * периодом обе даты пустые, и ключ тогда «..». ALL_PERIODS: все действующие строки.
     * ATTENTION: все периоды, но только ATTENTION_OUTCOMES, отбор в базе.
     */
    private function inPeriod(?string $period): Collection
    {
        if ($period === null) {
            return new Collection();
        }

        if ($period === self::ALL_PERIODS) {
            return AutoAuditResult::current()->with('client:id,name')->get();
        }

        if ($period === self::ATTENTION) {
            return AutoAuditResult::current()
                ->whereIn('outcome', AutoAuditResult::ATTENTION_OUTCOMES)
                ->with('client:id,name')
                ->get();
        }

        [$from, $to] = explode('..', $period, 2);

        return AutoAuditResult::current()
            ->with('client:id,name')
            ->when($from === '', fn ($q) => $q->whereNull('period_from'), fn ($q) => $q->whereDate('period_from', $from))
            ->when($to === '', fn ($q) => $q->whereNull('period_to'), fn ($q) => $q->whereDate('period_to', $to))
            ->get();
    }

    /**
     * Страница таблицы. Номер вне диапазона (после «Принять» строка ушла из фильтра, и
     * страниц стало меньше) сводим к ближайшей настоящей, а не показываем пустую.
     * Если передан row и страницы нет, открываем страницу с этой строкой.
     */
    private function paginate(Collection $results, Request $request): LengthAwarePaginator
    {
        $lastPage = max(1, (int) ceil($results->count() / self::PER_PAGE));
        $page     = $request->query('page');

        if (is_string($page) && ctype_digit($page)) {
            $page = min(max(1, (int) $page), $lastPage);
        } else {
            $row      = $request->query('row');
            $position = is_string($row) && ctype_digit($row)
                ? $results->search(fn (AutoAuditResult $r) => $r->id === (int) $row)
                : false;
            $page = $position === false ? 1 : intdiv($position, self::PER_PAGE) + 1;
        }

        return (new LengthAwarePaginator(
            $results->forPage($page, self::PER_PAGE)->values(),
            $results->count(),
            self::PER_PAGE,
            $page,
            ['path' => route('auto-audit.index')],
        // row нужен только при первом открытии: дальше страницу задаёт page.
        ))->appends($request->except(['page', 'row']));
    }

    /** @return array<int, string> номер проверки => подсказка со счетами фирмы */
    private static function ruleHints(): array
    {
        $tenant = Tenant::find(TenantContext::id());

        return array_map(
            fn (int $number) => AutoAuditRunner::hintFor($number, $tenant),
            array_combine(array_keys(AutoAuditRunner::RULES), array_keys(AutoAuditRunner::RULES)),
        );
    }

    private function allowedOnly(): void
    {
        abort_unless(self::visible(), 404);
    }

    /** Видна ли страница: вендору всегда, руководителю по флагу фирмы. Нужна и «Закрытию месяца» для ссылки сюда. */
    public static function visible(): bool
    {
        return Impersonation::isActive() || (bool) auth('employee')->user()?->canSeeAutoAudit();
    }

    private function state(): ?array
    {
        return Cache::get(RunAutoAuditJob::stateKey(TenantContext::id()));
    }

    /**
     * Фирма в ночном прогоне, а удачного прогона не было дольше NIGHTLY_LATE_HOURS: отдаём
     * время последнего (null, если не было ни одного). Иначе, и вне ночного прогона, null.
     *
     * Время берём из состояния прогона в кеше, а если его нет (кеш живёт неделю и может
     * быть сброшен), из AutoAuditResult::checkedAt: последнее обновление строк или запись
     * в журнале наблюдения. Журнал нужен с 22.12.2026: прогон с пропуском обновляет строки
     * только проверенных клиентов.
     *
     * @return array{last: ?CarbonImmutable}|null
     */
    private function nightlyLate(?array $state, mixed $checkedAt): ?array
    {
        if (!Tenant::find(TenantContext::id())?->autoAuditNightly()) {
            return null;
        }

        $finished = ($state['status'] ?? null) === RunAutoAuditJob::DONE && !empty($state['finished_at'])
            ? CarbonImmutable::parse($state['finished_at'])
            : null;
        $updated = $checkedAt ? CarbonImmutable::parse($checkedAt) : null;
        $last    = collect([$finished, $updated])->filter()->max();

        if ($last && $last->greaterThan(now()->subHours(self::NIGHTLY_LATE_HOURS))) {
            return null;
        }

        return ['last' => $last?->setTimezone(config('app.display_timezone'))];
    }

    private function isRunning(?array $state): bool
    {
        return ($state['status'] ?? null) === RunAutoAuditJob::RUNNING
            && CarbonImmutable::parse($state['started_at'])->greaterThan(now()->subMinutes(self::STALE_MINUTES));
    }

    /**
     * По порядку номеров проверок, внутри по клиенту. За все периоды сначала период, свежие
     * сверху: иначе июльская строка встанет между октябрьскими. Неразобранный период внизу.
     */
    private function sortKey(AutoAuditResult $result, bool $allPeriods = false): array
    {
        $byPeriod = $allPeriods
            ? [-($result->period_to?->timestamp ?? 0), -($result->period_from?->timestamp ?? 0)]
            : [];

        return [
            ...$byPeriod,
            (int) $result->rule,
            mb_strtolower($result->client?->name ?? ''),
            $result->outcome,
            // Последним id: при равных строках порядок один и тот же, и строка не
            // перескакивает между страницами от одного открытия к другому.
            $result->id,
        ];
    }
}
