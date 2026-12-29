<?php

namespace App\Services\AutoAudit;

use App\Models\AutoAuditFinding;
use App\Models\AutoAuditFindingMessage;
use App\Models\AutoAuditResult;
use App\Models\BuhTaskLog;
use App\Models\Client;
use App\Models\Employee;
use App\Models\EstimateItem;
use App\Models\Tenant;
use App\Support\Impersonation;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Вопросы автоаудита бухгалтеру: открытые находки глазами исполнителя.
 *
 * Кому задаём вопрос (executors):
 *   - «Нет документа»: тому, кто закрыл задачу без файла;
 *   - остальное: исполнителям задач, из которых взяты файлы строки. При «Не совпало» это
 *     оба, и кто делал ведомость, и кто делал отчёт;
 *   - исполнитель уволен: тому, кто ведёт этот БП у клиента по смете сейчас, а если
 *     там никого, ответственному за клиента. Он же может заменить файл в такой задаче;
 *   - задачи нет вовсе: ответственному за клиента.
 *
 * Бухгалтер видит только вопросы, которые ждут его ответа. Ответил, и вопрос уходит из
 * списка, пока руководитель не нажмёт «Не принято» или прогон не покажет, что после
 * замены файла всё ещё не сходится.
 *
 * Руководителю и бухгалтерам всё это видно только при флаге фирмы (autoaudit:access
 * --findings-on). Вендору, зашедшему в фирму, всегда.
 */
class AutoAuditQuestions
{
    private ?Tenant $tenant = null;

    /** Открыты ли вопросы в текущей фирме. */
    public static function enabled(): bool
    {
        return Impersonation::isActive()
            || (bool) Tenant::find(TenantContext::id())?->autoAuditFindingsEnabled();
    }

    /**
     * Все открытые вопросы фирмы вместе с тем, что нужно для решения «чей»: действующая
     * строка результата, задачи строки и клиент. Один проход на страницу.
     *
     * @return Collection<int, array{finding: AutoAuditFinding, result: AutoAuditResult, logs: Collection, client: ?Client}>
     */
    public function open(): Collection
    {
        $findings = AutoAuditFinding::open()->with('messages.employee:id,full_name')->orderBy('id')->get();

        if ($findings->isEmpty()) {
            return collect();
        }

        $results = AutoAuditResult::current()
            ->whereIn('outcome', AutoAuditResult::FINDING_OUTCOMES)
            ->get()
            ->keyBy(fn (AutoAuditResult $r) => $r->key());

        $logIds = $results->flatMap(fn (AutoAuditResult $r) => self::logIds($r))->unique()->values();

        $logs = BuhTaskLog::whereIn('id', $logIds)
            ->with([
                'employee' => fn ($q) => $q->withTrashed()->select('id', 'full_name', 'status', 'employment_status', 'deleted_at'),
                // Целиком: по service_id замена из вопроса проверяет формат файла.
                'estimateItem',
                'estimateItem.assignee:id,status,employment_status',
            ])
            ->get()
            ->keyBy('id');

        $clients = Client::withTrashed()
            ->whereIn('id', $findings->pluck('client_id')->unique())
            ->get(['id', 'name', 'responsible_employee_id'])
            ->keyBy('id');

        $branches = self::branchLabels($results);
        $estimate = $this->branchEstimate($findings->pluck('client_id')->unique()->all());

        return $findings
            ->filter(fn (AutoAuditFinding $f) => $results->has($f->key))
            ->map(fn (AutoAuditFinding $f) => [
                'finding' => $f,
                'result'  => $results[$f->key],
                'logs'    => collect(self::logIds($results[$f->key]))->map(fn (int $id) => $logs->get($id))->filter()->values(),
                'client'  => $clients->get($f->client_id),
                'branches' => $branches,
                'estimate' => $estimate,
            ])
            ->values();
    }

    /**
     * Подписи филиалов из сметы: номер строки сметы → branch_label. Один запрос на все строки.
     *
     * @param iterable<AutoAuditResult> $results
     * @return array<int, ?string>
     */
    public static function branchLabels(iterable $results): array
    {
        $ids = collect($results)
            ->flatMap(fn (AutoAuditResult $r) => array_column($r->sources ?? [], 'branch_id'))
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        return $ids->isEmpty() ? [] : EstimateItem::whereIn('id', $ids)->pluck('branch_label', 'id')->all();
    }

    /**
     * Строки сметы отчётов (ЕН, форма 161) у клиентов с вопросами и их задачи. По ним окно
     * вопроса показывает филиалы, от которых в сверке документа нет: задачи не было или она
     * ещё в работе. Два запроса на всю страницу.
     *
     * @return array{items: Collection, logs: Collection}
     */
    private function branchEstimate(array $clientIds): array
    {
        $refs = [];

        foreach (AutoAuditSources::SIDES as $side => $meta) {
            if ($side !== 'osv') {
                $refs[$meta['ref']] = $side;
            }
        }

        $items = EstimateItem::query()
            ->whereHas('estimate', fn ($q) => $q->whereIn('client_id', $clientIds))
            ->whereHas('service', fn ($q) => $q->whereIn('reference_id', array_keys($refs)))
            ->with(['estimate:id,client_id', 'service:id,reference_id'])
            ->orderBy('id')
            ->get()
            ->each(fn (EstimateItem $item) => $item->setAttribute('side', $refs[(int) $item->service->reference_id] ?? null));

        // Филиалы нужны только там, где строк у стороны больше одной.
        $items = $items
            ->groupBy(fn (EstimateItem $item) => $item->estimate->client_id . ':' . $item->side)
            ->filter(fn (Collection $group) => $group->count() > 1)
            ->flatten(1);

        $logs = $items->isEmpty() ? collect() : BuhTaskLog::whereIn('estimate_item_id', $items->pluck('id'))
            ->with(['employee' => fn ($q) => $q->withTrashed()->select('id', 'full_name')])
            ->get(['id', 'estimate_item_id', 'employee_id', 'year', 'month', 'status', 'force_closed', 'force_close_reason'])
            ->groupBy('estimate_item_id');

        return ['items' => $items->groupBy(fn (EstimateItem $item) => $item->estimate->client_id), 'logs' => $logs];
    }

    /**
     * Филиалы из сметы, которых нет среди документов строки: строка-пустышка на каждый,
     * без файла и без кнопки, с объяснением, почему документа нет.
     */
    private static function absentBranches(AutoAuditResult $result, Collection $sources, array $estimate, array $labels = []): array
    {
        $items = ($estimate['items'] ?? collect())->get($result->client_id);

        if (!$items || !$result->period_from || !$result->period_to) {
            return [];
        }

        $sides = collect($result->ruleNumbers())
            ->map(fn (int $n) => AutoAuditRunner::RULES[$n]['document'] ?? null)
            ->filter()
            ->unique()
            ->all();

        // Задачи за период идут следом за ним: за октябрь отчитываются в ноябре.
        $periodMonths = (int) round($result->period_from->toImmutable()->startOfMonth()->diffInMonths($result->period_to->toImmutable()->startOfMonth())) + 1;
        $window       = [];

        for ($i = 1; $i <= $periodMonths; $i++) {
            $window[] = $result->period_to->toImmutable()->startOfMonth()->addMonths($i)->format('Y-m');
        }

        $first = CarbonImmutable::createFromFormat('Y-m-d', $window[0] . '-01')->startOfDay();
        $last  = CarbonImmutable::createFromFormat('Y-m-d', end($window) . '-01')->endOfMonth();
        $known = $sources->pluck('branch_id')->filter()->map(fn ($id) => (int) $id)->all();
        $rows  = [];

        // Филиал узнаём и по подписи: смету перестраивают, старую строку закрывают и
        // заводят новую с тем же филиалом. Новая строка это не второй филиал, и строкой
        // «задачи не было» рядом с файлом старой она только путает (Совентус, 24.11.2026).
        $label = fn ($id) => mb_strtolower(trim((string) ($labels[(int) $id] ?? ''))) ?: 'основной';
        $seen  = [];

        foreach ($sources as $source) {
            if (!empty($source['branch_id']) && !empty($source['side'])) {
                $seen[$source['side']][$label($source['branch_id'])] = true;
            }
        }

        foreach ($items as $item) {
            if (!in_array($item->side, $sides, true) || in_array((int) $item->id, $known, true)) {
                continue;
            }

            if (isset($seen[$item->side][$label($item->id)])) {
                continue;
            }

            $seen[$item->side][$label($item->id)] = true;

            // Филиал закрыли в смете раньше периода: его не ждём.
            if ($item->tasksEndAt() && $item->tasksEndAt()->lt($first)) {
                continue;
            }

            $logs = ($estimate['logs']->get($item->id) ?? collect())
                ->filter(fn (BuhTaskLog $log) => in_array(sprintf('%04d-%02d', $log->year, $log->month), $window, true));
            $log = $logs->sortByDesc('id')->first();

            $note = match (true) {
                !$log && $item->tasksStartFrom()?->gt($last) => 'Задачи не было: филиал добавили в смету позже',
                !$log                                         => 'Задачи за этот период нет',
                (bool) $log->force_closed                     => 'Задача закрыта без отчёта' . (($r = BuhTaskLog::FORCE_REASONS[$log->force_close_reason][1] ?? null) ? ": «{$r}»" : ''),
                !in_array($log->status, AutoAuditSources::DONE_STATUSES, true) => 'Задача ещё в работе',
                default                                       => 'Файл задачи не подошёл к этому периоду',
            };

            $rows[] = [
                'side'        => $item->side,
                'label'       => AutoAuditSources::SIDES[$item->side]['label'],
                'log_id'      => null,
                'branch_id'   => $item->id,
                'employee'    => AutoAuditSources::shortName($log?->employee?->full_name),
                'document_id' => null,
                'name'        => null,
                'status'      => 'absent',
                'value'       => null,
                'note'        => $note,
            ];
        }

        return $rows;
    }

    /**
     * Филиал каждого источника, если документ этой стороны сдают несколько филиалов.
     *
     * Филиалы различаем по строке сметы. Пока строка у стороны одна, подписи не нужны: это
     * обычный клиент. Строка без подписи у филиального БП это основное подразделение.
     *
     * @return array<int, ?string> индекс источника → подпись филиала или null
     */
    private static function sourceBranches(Collection $sources, array $labels): array
    {
        $branched = $sources
            ->groupBy(fn (array $s) => $s['side'] ?? $s['label'] ?? '')
            ->filter(fn (Collection $side) => $side->pluck('branch_id')->filter()->unique()->count() > 1)
            ->keys()
            ->all();

        return $sources->map(function (array $s) use ($branched, $labels) {
            if (!in_array($s['side'] ?? $s['label'] ?? '', $branched, true) || empty($s['branch_id'])) {
                return null;
            }

            return trim((string) ($labels[(int) $s['branch_id']] ?? '')) ?: 'основной';
        })->all();
    }

    /**
     * Вопросы, которые ждут ответа этого сотрудника.
     *
     * @return Collection<int, array> то же, что open(), плюс fixable: задачи, файл которых
     *                                сотрудник может заменить или приложить сам
     */
    public function forEmployee(Employee $employee): Collection
    {
        return $this->open()
            ->filter(fn (array $q) => in_array($employee->id, $this->executors($q), true))
            ->filter(fn (array $q) => $q['finding']->awaitsAnswer($q['result']))
            ->map(fn (array $q) => $q + ['fixable' => $this->fixable($q, $employee)])
            ->values();
    }

    /**
     * Кому задаём вопрос: id сотрудников.
     *
     * @param array{result: AutoAuditResult, logs: Collection, client: ?Client} $question
     */
    public function executors(array $question): array
    {
        $ids = $question['logs']
            ->map(fn (BuhTaskLog $log) => $this->answers($log, $question['client']))
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($ids) {
            return $ids;
        }

        // Задачи нет вовсе. Спрашиваем с ответственного.
        $responsible = $question['client']?->responsible_employee_id;

        return $responsible ? [(int) $responsible] : [];
    }

    /**
     * Задачи строки, файл которых сотрудник может заменить или приложить сам: свои, и
     * задачи ушедшего исполнителя, если этот БП у клиента теперь ведёт он (Искендер,
     * 28.10.2026). Иначе файл уволенного не мог заменить никто.
     */
    public function fixable(array $question, Employee $employee): Collection
    {
        return $question['logs']->filter(fn (BuhTaskLog $log) => $this->answers($log, $question['client']) === (int) $employee->id)->values();
    }

    /**
     * Кто отвечает за задачу: её исполнитель. Ушёл, значит тот, кто ведёт этот БП у
     * клиента по смете сейчас, а если там никого, ответственный за клиента.
     */
    private function answers(BuhTaskLog $log, ?Client $client): ?int
    {
        foreach ([$log->employee, $log->estimateItem?->assignee] as $employee) {
            if (self::works($employee)) {
                return (int) $employee->id;
            }
        }

        $responsible = $client?->responsible_employee_id;

        return $responsible ? (int) $responsible : null;
    }

    /** Работает: не удалён, учётка открыта и не уволен. У уволенного учётка бывает открыта. */
    private static function works(?Employee $employee): bool
    {
        return $employee
            && !$employee->trashed()
            && $employee->status === Employee::STATUS_ACTIVE
            && !$employee->isFired();
    }

    /**
     * Задачи, из-за которых вопрос. У «нет документа» это задачи без файла и задачи
     * пропущенного месяца с чужим файлом (gap); остальное берём по файлам строки.
     *
     * @return int[]
     */
    public static function logIds(AutoAuditResult $result): array
    {
        $sources = collect($result->sources ?? []);

        if ($result->outcome === AutoAuditResult::MISSING_DOCUMENT) {
            $sources = $sources->filter(fn (array $s) => self::blocks($s));
        }

        return $sources->pluck('log_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /** Источник «нет документа», из-за которого вопрос: задача без файла или с чужим файлом. */
    private static function blocks(array $source): bool
    {
        return ($source['status'] ?? null) === AutoAuditRunner::SOURCE_MISSING || !empty($source['gap']);
    }

    /**
     * Вопрос в том виде, в каком его рисует БухЗадачник.
     *
     * fix: задачи, куда сотрудник может приложить файл сам. action replace, когда в задаче
     * есть файлы строки (заменить их), attach, когда задача закрыта без файла.
     *
     * $links передаёт тот, кто рисует сразу много вопросов: так документы подтягиваются
     * одним проходом на все, а не на каждый вопрос.
     */
    public function toFront(array $question, ?SourceDocumentLinks $links = null): array
    {
        /** @var AutoAuditFinding $finding */
        /** @var AutoAuditResult $result */
        $finding = $question['finding'];
        $result  = $question['result'];
        $sources = collect($result->sources ?? [])->values();
        $links ??= SourceDocumentLinks::for([$result]);
        $labels  = ($question['branches'] ?? self::branchLabels([$result])) + self::estimateLabels($question['estimate'] ?? []);
        $sources = $sources->merge(self::absentBranches($result, $sources, $question['estimate'] ?? [], $labels))->values();
        $branches = self::sourceBranches($sources, $labels);
        $fixable  = ($question['fixable'] ?? collect())->pluck('id')->map(fn ($id) => (int) $id)->all();

        $rejection = self::rejection($finding);

        return [
            'uid'           => 'audit_' . $finding->id,
            'id'            => $finding->id,
            'result_id'     => $result->id,
            'client_id'     => $finding->client_id,
            'client_name'   => $question['client']?->name ?? 'клиент удалён',
            'outcome'       => $result->outcome,
            'outcome_label' => AutoAuditResult::LABELS[$result->outcome] ?? $result->outcome,
            'period_label'  => $result->periodLabel(),
            'period_from'   => $result->period_from?->toDateString(),
            'subject'       => $this->subject($result),
            'rules'         => array_map(
                fn (int $n) => '№' . $n . ' ' . (AutoAuditRunner::RULES[$n]['name'] ?? ''),
                $result->ruleNumbers(),
            ),
            // Подсказка к каждой проверке, по порядку rules: что с чем сверяли, со счетами фирмы.
            'rule_hints'    => array_map(
                fn (int $n) => isset(AutoAuditRunner::RULES[$n]) ? AutoAuditRunner::hintFor($n, $this->tenant()) : '',
                $result->ruleNumbers(),
            ),
            'left_value'    => $result->left_value,
            'right_value'   => $result->right_value,
            'difference'    => $result->difference,
            // Проверка внутри одной ОСВ: сравнивать не с чем, окно показывает только остатки.
            'sheet_only'    => $result->sheetOnly(),
            // Чем подписать два числа: у №16 слева не ОСВ, а отчёт по НДС.
            'left_label'    => AutoAuditSources::SIDES[AutoAuditRunner::leftSide((int) $result->rule)]['label'],
            'right_label'   => AutoAuditRunner::leftSide((int) $result->rule) === 'osv' ? 'Документ' : 'Реестр ЭСФ',
            'advice'        => AutoAuditRunner::RULES[(int) $result->rule]['advice'] ?? null,
            'reason'        => $result->reason,
            'days'          => $finding->daysOpen(),
            'fix_failed'    => $finding->fixDidNotHelp($result),
            'outdated'      => $finding->explanationOutdated($result),
            'rejection'     => $rejection ? [
                'author' => $rejection->authorName(),
                'date'   => $rejection->created_at->format('d.m.Y'),
                'body'   => $rejection->body,
            ] : null,
            'sources'       => $sources->map(fn (array $s, int $i) => [
                'label'    => $s['label'] ?? '',
                'side'     => $s['side'] ?? null,
                'branch'   => $branches[$i] ?? null,
                'log_id'   => isset($s['log_id']) ? (int) $s['log_id'] : null,
                'document_id' => $s['document_id'] ?? null,
                // Что сотрудник может сделать с этим документом сам: заменить именно его или
                // приложить файл в задачу, закрытую без файла. Заменённый ждёт прогона.
                'action'   => $this->sourceAction($s, $fixable, $links),
                'employee' => $s['employee'] ?? null,
                'month'    => $s['task_month'] ?? null,
                'name'     => $s['name'] ?? null,
                'url'      => $links->url($s),
                'replaced' => $links->replaced($s),
                'current'  => $links->current($s),
                'value'    => $s['value'] ?? null,
                'reason'   => $s['reason'] ?? null,
                'gap'      => !empty($s['gap']),
                // Филиал из сметы без документа в сверке: почему его нет.
                'note'     => $s['note'] ?? null,
            ])->values()->all(),
            'fix'           => ($question['fixable'] ?? collect())->map(function (BuhTaskLog $log) use ($sources) {
                $source = $sources->firstWhere('log_id', $log->id);
                $files  = $sources->where('log_id', $log->id)->pluck('name')->filter()->values()->all();

                // Задача ушедшего: пусть будет видно, что файл меняют за него.
                $owner = self::works($log->employee) ? '' : ', исполнитель ' . (($source['employee'] ?? null) ? $source['employee'] . ' ' : '') . 'не работает';

                return [
                    'log_id' => $log->id,
                    'label'  => ($source['label'] ?? 'Задача') . ' за ' . sprintf('%02d.%d', $log->month, $log->year) . $owner,
                    'action' => $files ? 'replace' : 'attach',
                    'files'  => $files,
                ];
            })->values()->all(),
        ];
    }

    /** Подписи филиалов из сметы, загруженной в branchEstimate. */
    private static function estimateLabels(array $estimate): array
    {
        return ($estimate['items'] ?? collect())->flatten(1)->pluck('branch_label', 'id')->all();
    }

    /** replace, attach или null: кнопка у строки документа в окне вопроса. */
    private function sourceAction(array $source, array $fixable, SourceDocumentLinks $links): ?string
    {
        if (!in_array((int) ($source['log_id'] ?? 0), $fixable, true) || $links->replaced($source)) {
            return null;
        }

        if (!empty($source['document_id'])) {
            return 'replace';
        }

        return ($source['status'] ?? null) === AutoAuditRunner::SOURCE_MISSING ? 'attach' : null;
    }

    /**
     * О чём вопрос, коротко, для строки списка. У сверки это проверка, у беды с документом
     * сам документ: «Нет документа: Отчёт по ЕН» говорит больше, чем «2 проверки».
     */
    /** Фирма текущего запроса: её счета идут в подсказки. Одна на все вопросы списка. */
    private function tenant(): ?Tenant
    {
        if ($this->tenant?->id !== TenantContext::id()) {
            $this->tenant = Tenant::find(TenantContext::id());
        }

        return $this->tenant;
    }

    private function subject(AutoAuditResult $result): string
    {
        $sources = collect($result->sources ?? []);

        return match (true) {
            $result->outcome === AutoAuditResult::MISMATCH => $result->ruleName(),
            // Задачи без файла нет только в квартале без ведомости за месяц.
            $result->outcome === AutoAuditResult::MISSING_DOCUMENT => $sources->filter(fn (array $s) => self::blocks($s))->pluck('label')->unique()->join(', ') ?: 'ОСВ',
            default => $sources->pluck('label')->unique()->join(', '),
        };
    }

    /**
     * Строки для всплывающей карточки уведомлений (TaskAlertController).
     *
     * Показываем только то, что случилось после последнего «Понятно» (eventAt):
     *   - «Не принято»: отдельной строкой на вопрос, с комментарием руководителя. По сути
     *     это возврат на доработку;
     *   - остальное одной строкой-сводкой «N вопросов по вашим задачам». Списком нельзя:
     *     у кого вопросов два десятка, они вытеснили бы из карточки возвраты.
     *
     * Ключи: audit:finding:ID и audit:summary. «Понятно» по любому из них ставит одну
     * отметку времени у самого сотрудника (markSeen), чужие вопросы ключом не погасить.
     *
     * @return array<int, array>
     */
    public function alerts(Employee $employee): array
    {
        $seen = $employee->audit_alert_seen_at;

        $fresh = $this->forEmployee($employee)
            ->filter(fn (array $q) => $seen === null || $this->eventAt($q)->greaterThan($seen))
            ->values();

        if ($fresh->isEmpty()) {
            return [];
        }

        [$rejected, $rest] = $fresh->partition(fn (array $q) => self::rejection($q['finding']) !== null);

        $links = SourceDocumentLinks::for($rejected->pluck('result'));

        $items = $rejected->map(function (array $q) use ($links) {
            $front     = $this->toFront($q, $links);
            $rejection = self::rejection($q['finding']);

            return [
                'key'         => 'audit:finding:' . $q['finding']->id,
                'kind'        => 'audit_rejected',
                'name'        => $front['outcome_label'] . ($front['subject'] ? ': ' . $front['subject'] : ''),
                'client_name' => $front['client_name'] . ', ' . $front['period_label'],
                'due_date'    => null,
                'from_name'   => $rejection->authorName(),
                'comment'     => $rejection->body,
            ];
        })->values();

        if ($rest->isNotEmpty()) {
            $n = $rest->count();

            $items->push([
                'key'         => 'audit:summary',
                'kind'        => 'audit',
                'name'        => $n . ' ' . self::plural($n, ['вопрос', 'вопроса', 'вопросов']) . ' по вашим задачам',
                // «21 нет документа, 2 не тот документ»: что это за вопросы, без списка.
                'client_name' => $rest->countBy(fn (array $q) => $q['result']->outcome)
                    ->sortDesc()
                    ->map(fn (int $count, string $outcome) => $count . ' ' . mb_strtolower(AutoAuditResult::LABELS[$outcome] ?? $outcome))
                    ->join(', '),
                'due_date'    => null,
                'from_name'   => null,
                'comment'     => null,
            ]);
        }

        return $items->all();
    }

    /** «Понятно»: всё, что было до этой минуты, больше не всплывает. Только у себя. */
    public function markSeen(Employee $employee): void
    {
        $employee->forceFill(['audit_alert_seen_at' => now()])->save();
    }

    /**
     * Когда по вопросу случилось последнее, о чём стоит сказать: открыли находку, сменился
     * итог (новая строка результата), кто-то написал. Своё объяснение сюда тоже попадает,
     * но такой вопрос ждёт руководителя, а не бухгалтера, и в уведомление не идёт вовсе.
     *
     * Исправление, которое не помогло, видно по строке, а не по событию: прогон её не
     * пересоздаёт. Тогда берём время самого «Исправил»: вопрос всплывёт, если «Понятно»
     * нажимали до замены файла.
     */
    public function eventAt(array $question): CarbonInterface
    {
        $times = array_filter([
            $question['finding']->created_at,
            $question['result']->created_at,
            $question['finding']->messages->last()?->created_at,
        ]);

        return max($times);
    }

    private static function plural(int $n, array $forms): string
    {
        $m10 = $n % 10;
        $m100 = $n % 100;

        return $forms[$m10 === 1 && $m100 !== 11 ? 0 : ($m10 >= 2 && $m10 <= 4 && ($m100 < 10 || $m100 >= 20) ? 1 : 2)];
    }

    /** Последний комментарий руководителя «Не принято», если вопрос вернулся с ним. */
    public static function rejection(AutoAuditFinding $finding): ?AutoAuditFindingMessage
    {
        $last = $finding->messages->last();

        return $last?->kind === AutoAuditFindingMessage::REJECTED ? $last : null;
    }
}
