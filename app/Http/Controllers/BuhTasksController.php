<?php

namespace App\Http\Controllers;

use App\Models\AutoAuditFinding;
use App\Models\AutoAuditFindingMessage;
use App\Models\BuhAdhocTask;
use App\Models\BuhTaskDocument;
use App\Models\BuhTaskLog;
use App\Services\Dashboard\SlotLog;
use App\Models\Client;
use App\Models\Employee;
use App\Models\Estimate;
use App\Models\EstimateItem;
use App\Models\Service;
use App\Models\TaskReminder;
use App\Services\AdhocAssignments;
use App\Services\AutoAudit\AutoAuditQuestions;
use App\Services\AutoAudit\SourceDocumentLinks;
use App\Services\EventTriggeredTasks;
use App\Support\Impersonation;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class BuhTasksController extends Controller
{
    /** Глубина истории вкладки «Выполненные» (дней назад) */
    private const COMPLETED_HISTORY_DAYS = 90;

    /**
     * Сколько дней выполненное поручение висит во вкладке «Я поручил».
     * Вкладка — про контроль текущего, а не архив: закрытое нужно лишь для того,
     * чтобы поручивший успел заметить, что работа сделана. Срок написан на самой
     * вкладке, менять число — только вместе с подписью в шаблоне.
     */
    private const ASSIGNED_DONE_DAYS = 30;

    // Победитель среди логов одного слота выбирается в SlotLog: дубли остались от
    // переназначения БП (прежний исполнитель закрыл период, новому завёлся свой лог,
    // до того, как отметка стала общей, см. logsForSlots()).

    /** Максимум документов на одну задачу */
    private const MAX_DOCUMENTS = 10;

    /** Расширения, которые нельзя загружать (исполняемые на сервере/клиенте) */
    private const FORBIDDEN_EXTENSIONS = [
        'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'pht',
        'cgi', 'pl', 'sh', 'bash', 'exe', 'bat', 'cmd', 'com',
        'htaccess', 'hta', 'js', 'mjs', 'html', 'htm', 'shtml', 'xhtml', 'svg',
    ];

    /**
     * Что можно приложить к задаче эталонного БП.
     *
     * У остальных БП ограничений нет: там документ читает человек, и запрещать ему
     * скриншот или фотографию не за что. А здесь документ идёт в автопроверку, и всё,
     * кроме этих трёх форматов, она прочитать не сможет — честнее сказать об этом сразу,
     * чем оставить задачу закрытой документом, который никто не разберёт.
     */
    private const AUTOAUDIT_EXTENSIONS = ['pdf', 'xls', 'xlsx'];

    /** Правило валидации загружаемого документа (общее для всех точек загрузки). */
    /**
     * Отчётный период выполненной задачи: «за июль», «за 2 квартал», «за 2025 год».
     *
     * Считается от месяца срока — year/month лога. Точную дату восстанавливать не нужно:
     * reportingPeriodLabel смотрит только на месяц и год. У еженедельных периода словами
     * нет (вернётся null) — такие вхождения различают по due_date, как и в активном списке.
     */
    private function reportingPeriodForLog(BuhTaskLog $log, ?EstimateItem $item, int $curYear): ?string
    {
        if (!$item?->periodicity) {
            return null;
        }

        return Service::reportingPeriodLabel(
            Service::kindForPeriodicity($item->periodicity),
            CarbonImmutable::create($log->year, $log->month, 1),
            $curYear,
        );
    }

    private function documentFileRules(bool $required = true, ?Service $service = null): array
    {
        $rules = [
            $required ? 'required' : 'nullable',
            'file',
            'max:40960',
            function ($attribute, $value, $fail) {
                $ext = strtolower($value->getClientOriginalExtension());
                if (in_array($ext, self::FORBIDDEN_EXTENSIONS, true)) {
                    $fail('Файлы этого типа загружать нельзя');
                }
            },
        ];

        if ($service?->reference_id) {
            $rules[] = function ($attribute, $value, $fail) {
                $ext = strtolower($value->getClientOriginalExtension());

                if (!in_array($ext, self::AUTOAUDIT_EXTENSIONS, true)) {
                    $fail('Этот бизнес-процесс участвует в автопроверке. '
                        . 'Приложите отчёт в PDF или выгрузку в Excel (xls, xlsx).');
                }
            };
        }

        return $rules;
    }

    /**
     * Можно ли менять документы задачи: нельзя на проверке; у корневой задачи /
     * внеплановой — также после закрытия. Подпункт чеклиста (дочерний лог) остаётся
     * редактируемым после отметки галочки, но блокируется вместе с родительской
     * задачей — когда она закрыта или ушла на проверку.
     */
    private function documentsLocked(BuhTaskLog|BuhAdhocTask $task): bool
    {
        if ($task->status === 'review') {
            return true;
        }

        if ($task instanceof BuhAdhocTask) {
            return $task->status === 'completed';
        }

        $parentItemId = $task->estimateItem?->parent_id;
        if (!$parentItemId) {
            return $task->status === 'completed';
        }

        // Подпункт: смотрим состояние родительской задачи (тот же слот, что в complete()).
        // Ищем по слоту, а не по сотруднику: после переназначения родитель мог остаться
        // за прежним исполнителем, и блокировка должна работать по нему же.
        $parentLog = $this->pickLog(
            BuhTaskLog::where('client_id', $task->client_id)
                ->where('year', $task->year)
                ->where('month', $task->month)
                ->where('estimate_item_id', $parentItemId)
                ->when($task->due_date,
                    fn ($q) => $q->whereDate('due_date', $task->due_date),
                    fn ($q) => $q->whereNull('due_date'))
                ->get()
        );

        return $parentLog && in_array($parentLog->status, ['completed', 'review'], true);
    }

    /**
     * Отсечка backlog: задачи со сроком РАНЬШЕ этой даты не показываем вообще
     * (разовая очистка накопившейся просрочки до июля 2026). Единая с воркером
     * напоминаний (GenerateTaskReminders::BACKLOG_CUTOFF).
     */
    private const BACKLOG_CUTOFF = '2026-07-01';

    public function index(Request $request)
    {
        $employee = auth('employee')->user();

        $year  = (int) $request->get('year',  now()->year);
        $month = (int) $request->get('month', now()->month);
        $year  = max(2020, min(2030, $year));
        $month = max(1, min(12, $month));

        // Клиент «принадлежит» сотруднику, если он исполнитель хотя бы одного БП сметы
        // (estimate_items.assignee_id), либо — при пустом assignee — ответственный клиента.
        $assignedToEmployee = fn ($q) => $q
            ->where('responsible_employee_id', $employee->id)
            ->orWhereHas('estimates.rootItems', fn ($i) => $i
                ->whereNull('parent_id')
                ->where('assignee_id', $employee->id));

        // Мои клиенты — те, где я ответственный (главбух). Зона видимости команды строится
        // ТОЛЬКО от них: главбух ведёт свои компании и следит за задачами по ним, кто бы их
        // ни делал. Задачи бухгалтера по чужим компаниям и без компании — не его дело.
        // Раньше «моим бухгалтером» становился любой, кому назначен хоть один БП моих клиентов,
        // и тогда ВСЕ его задачи (включая самозаведённые внеплановые) сыпались главбуху.
        $myClientIds = Client::where('responsible_employee_id', $employee->id)->pluck('id');

        // Клиенты с задачами этого сотрудника, с непустой сметой (одна на клиента)
        $clients = $this->estimateClients(fn ($q) => $q->where($assignedToEmployee));

        // Компании для формы «Добавить задачу»: те, что видит автор, и среди них — какие
        // закреплены за каждым сотрудником. Под сотрудником форма показывает только его.
        $allClients      = AdhocAssignments::authorClients($employee);
        $employeeClients = AdhocAssignments::linkedClientIds($allClients->pluck('id'));

        $today       = CarbonImmutable::now()->startOfDay();
        $todayStr    = $today->toDateString();
        $year        = $today->year;
        $month       = $today->month;

        // Логи плановых задач всей зоны видимости, по слотам (см. slotLogs). Раньше логи брались
        // только свои, и после смены исполнителя БП закрытые прошлые периоды всплывали у нового
        // бухгалтера как «просрочено». Кому какой лог показать, решает logForEmployee().
        $logs = $this->slotLogs(fn ($q) => $q
            ->whereIn('client_id', $clients->pluck('id'))
            ->orWhere('employee_id', $employee->id), $today);

        // Все внеплановые задачи сотрудника (невыполненные висят, пока не закроют)
        $adhocs = BuhAdhocTask::where('employee_id', $employee->id)
            ->with('client', 'documents', 'creator:id,full_name')
            ->get();

        // Имена для «До вас» в карточке задачи.
        $employeeNames = Employee::pluck('full_name', 'id');
        $services = $this->estimateServices($clients);

        // Плановые задачи из сметы.
        // Берём реальные даты срока от старта обслуживания клиента до +30 дней, затем оставляем:
        //  - просроченные невыполненные (все), предстоящие в пределах 30 дней, выполненные сегодня.
        // Квартальные/годовые всплывают сами за 30 дней до срока. Позиции без расписания
        // (ручные one_time или БП без периодичности) показываем как текущую задачу.
        $tasks = $this->plannedRows($employee, $clients, $logs, $services, $employeeNames, $today, false);

        // Задачи бухгалтеров по моим клиентам грузятся по тумблеру (teamTab). Здесь только
        // ответ, показывать ли тумблер: на моих клиентах есть БП другого исполнителя или
        // незакрытое внеплановое бухгалтера. Сами строки считать дорого: у главбуха на
        // всю фирму это треть времени страницы, а тумблер включают не каждый раз.
        $hasTeam = $this->hasTeam($employee, $clients, $myClientIds);

        // Внеплановые задачи показываем ВСЕ независимо от месяца (ручные поручения, не в смете):
        // невыполненные висят, пока не закроют; выполненные — только в день закрытия.
        foreach ($adhocs as $adhoc) {
            if ($adhoc->status === 'completed') {
                // как и плановые: остаётся в наборе, только если закрыта в текущем месяце
                $completedThisMonth = $adhoc->completed_at
                    && $adhoc->completed_at->year === $year && $adhoc->completed_at->month === $month;
                if (!$completedThisMonth) {
                    continue;
                }
            }

            // Дата срока внеплановой (если задан день)
            $adhocDate = $adhoc->due_day
                ? CarbonImmutable::create($adhoc->year, $adhoc->month, min((int) $adhoc->due_day, CarbonImmutable::create($adhoc->year, $adhoc->month, 1)->daysInMonth))
                : null;

            $tasks[] = [
                'uid'             => 'adhoc_' . $adhoc->id,
                'type'            => 'adhoc',
                'is_custom'       => true,
                'adhoc_id'        => $adhoc->id,
                // Кто поручил — показываем, только когда задачу завёл кто-то другой
                'assigned_by_name' => $adhoc->isAssignment() ? $adhoc->creator?->full_name : null,
                'client_id'       => $adhoc->client_id,
                'client_name'     => $adhoc->client?->name,
                'year'            => $adhoc->year,
                'month'           => $adhoc->month,
                'name'            => $adhoc->name,
                'service_group'   => null,
                'cost'            => (float) $adhoc->cost,
                'periodicity'     => null,
                'reporting_period' => null,
                'due_day'         => $adhoc->due_day,
                'due_date'        => $adhocDate?->toDateString(),
                'comment'         => null,
                'description'     => $adhoc->description,
                'requires_review' => $adhoc->requires_review,
                'status'          => $adhoc->status,
                'elapsed_seconds' => $this->calcElapsed($adhoc),
                'review_comment'  => $adhoc->review_comment,
                'employee_comment' => $adhoc->employee_comment,
                'quantity'        => 1,
                'allows_quantity' => false,
                'actual_quantity' => null,
                'requires_document' => (bool) $adhoc->requires_document,
                // Снять требование может только автор — у задачи себе это сам исполнитель.
                'can_waive_document' => (int) $adhoc->created_by === (int) $employee->id,
                'documents'       => $this->docs($adhoc),
                'clarification'   => $adhoc->clarification,
                // Задача родилась сама, после выполнения другой — иначе её появление
                // выглядит как сбой. Название родителя снято при создании.
                'from_event'      => $adhoc->isTriggered(),
                'from_event_name' => $adhoc->trigger_source_name,
                // Подпункты, снятые с услуги при создании: закрыть задачу можно
                // только когда все отмечены — то же правило, что и у плановых
                'children'        => $adhoc->checklistForView(),
            ];
        }

        // === Проверка главбуха (шаг 7.1): задачи на проверке от бухгалтеров МОИХ клиентов ===
        // Главбух (клиент, где он responsible_employee_id) видит в своём же списке задачи в статусе
        // review, сделанные НЕ им самим, с пометкой «от бухгалтера». Свои review-задачи уже попали
        // в $tasks выше как обычные строки исполнителя (employee_id == $employee->id), поэтому здесь
        // их исключаем — иначе задвоятся. Действия «принять/вернуть» появятся отдельным шагом.
        if ($myClientIds->isNotEmpty()) {
            $reviewPlanned = BuhTaskLog::where('status', 'review')
                ->whereIn('client_id', $myClientIds)
                ->where('employee_id', '!=', $employee->id)
                ->whereHas('estimateItem', fn ($q) => $q->whereNull('parent_id')) // подпункты на проверку не ходят
                ->with(['estimateItem.service', 'client:id,name', 'employee:id,full_name', 'documents'])
                ->get();
            foreach ($reviewPlanned as $log) {
                $item    = $log->estimateItem;
                $service = $item?->service;
                $tasks[] = [
                    'uid'             => 'review_log_' . $log->id,
                    'type'            => 'planned',
                    'item_id'         => $item?->id,
                    'log_id'          => $log->id,
                    'review_for_head' => true,
                    // Номер исполнителя, а не только имя: по нему работает фильтр «Исполнитель»
                    // в общем списке. Без него задача бухгалтера, дошедшая до проверки, выпадала
                    // бы из отбора по этому бухгалтеру ровно на той стадии, где её и контролируют.
                    'doer_id'         => $log->employee_id,
                    'doer_name'       => $log->employee?->full_name,
                    'client_id'       => $log->client_id,
                    'client_name'     => $log->client?->name,
                    'year'            => $log->year,
                    'month'           => $log->month,
                    'name'            => $item?->name ?? '—',
                    'branch_label'    => $item?->branch_label,
                    'service_group'   => $service?->service_group,
                    'cost'            => (float) ($item?->total ?? 0),
                    'periodicity'     => $item?->periodicity,
                    'reporting_period' => null,
                    'due_day'         => null,
                    'due_date'        => $log->due_date?->toDateString(),
                    'comment'         => $service?->comment,
                    'description'     => $service?->description,
                    'status'          => 'review',
                    'elapsed_seconds' => $this->calcElapsed($log),
                    'review_comment'  => $log->review_comment,
                    'employee_comment' => $log->employee_comment,
                    'quantity'        => (int) ($item?->quantity ?? 0),
                    'allows_quantity' => (bool) ($service?->allows_quantity),
                    'actual_quantity' => $log->actual_quantity,
                    'requires_document' => (bool) ($service?->requires_document),
                    // Эталонный БП: к его задачам принимаем только машиночитаемые форматы,
                    // и выбор файла сразу сужаем — иначе человек узнает об отказе после загрузки.
                    'autoaudit' => (bool) ($service?->reference_id),
                    'documents'       => $this->docs($log),
                    'force_closed'        => (bool) $log->force_closed,
                    'force_close_comment' => $log->forceCloseNote(),
                    'children'        => [],
                ];
            }
        }

        // Внеплановые задачи на проверке — тем же блоком, но охват шире, чем «мои клиенты»:
        // поручение принимает тот, кто поручил, даже если клиент чужой или не указан вовсе.
        // Поэтому берём кандидатов (мои клиенты + мои поручения) и оставляем те, где
        // проверяющий — действительно я, иначе показали бы кнопки, упирающиеся в 403.
        $reviewAdhoc = BuhAdhocTask::where('status', 'review')
            ->where('employee_id', '!=', $employee->id)
            ->where(fn ($q) => $q
                ->whereIn('client_id', $myClientIds)
                ->orWhere('created_by', $employee->id))
            ->with(['client:id,name,responsible_employee_id', 'employee:id,full_name', 'creator:id,status', 'documents'])
            ->get()
            ->filter(fn ($a) => $this->reviewerForAdhoc($a) === $employee->id);

        foreach ($reviewAdhoc as $a) {
            $adhocDate = $a->due_day
                ? CarbonImmutable::create($a->year, $a->month, min((int) $a->due_day, CarbonImmutable::create($a->year, $a->month, 1)->daysInMonth))
                : null;
            $tasks[] = [
                'uid'             => 'review_adhoc_' . $a->id,
                'type'            => 'adhoc',
                'is_custom'       => true,
                'adhoc_id'        => $a->id,
                'review_for_head' => true,
                'assigned_by_me'  => (int) $a->created_by === $employee->id, // «я поручил» — подпись в карточке
                'doer_id'         => $a->employee_id, // для фильтра «Исполнитель», см. плановые выше
                'doer_name'       => $a->employee?->full_name,
                'client_id'       => $a->client_id,
                'client_name'     => $a->client?->name,
                'year'            => $a->year,
                'month'           => $a->month,
                'name'            => $a->name,
                'service_group'   => null,
                'cost'            => (float) $a->cost,
                'periodicity'     => null,
                'reporting_period' => null,
                'due_day'         => $a->due_day,
                'due_date'        => $adhocDate?->toDateString(),
                'comment'         => null,
                'description'     => $a->description,
                'requires_review' => $a->requires_review,
                'status'          => 'review',
                'elapsed_seconds' => $this->calcElapsed($a),
                'review_comment'  => $a->review_comment,
                'employee_comment' => $a->employee_comment,
                'quantity'        => 1,
                'allows_quantity' => false,
                'actual_quantity' => null,
                'requires_document' => false,
                'documents'       => $this->docs($a),
                'clarification'   => $a->clarification,
                'children'        => $a->checklistForView(),
            ];
        }


        // «Сроки по клиентам» — уведомление (только чтение): просроченные и сегодняшние
        // НЕвыполненные задачи из того же списка $tasks, что и таблица. Завершать отсюда нельзя.
        // Это сводка-сигнал: их могут быть сотни, поэтому в разметку отдаём СЧЁТЧИКИ + первые N
        // (самые свежие), а не все строки — иначе блок рисует сотни DOM-узлов на каждый заход.
        $dueItems = collect($tasks)
            ->filter(fn ($t) => !empty($t['due_date'])
                && $t['due_date'] <= $todayStr
                && !in_array($t['status'], ['completed', 'review'], true))
            ->sortByDesc('due_date')->values(); // свежие сверху: сегодня и недавняя просрочка

        $reminderCounts = [
            'overdue' => $dueItems->where('due_date', '<', $todayStr)->count(),
            'today'   => $dueItems->where('due_date', $todayStr)->count(),
        ];
        $reminders = $dueItems->take(50)->map(fn ($t) => [
            'client_name'  => $t['client_name'] ?? '—',
            'name'         => $t['name'],
            'branch_label' => $t['branch_label'] ?? null,
            'due_date'     => $t['due_date'],
        ])->all();

        $completedDays = self::COMPLETED_HISTORY_DAYS;

        // === Вкладка «Я поручил» ===
        // Задачи, которые сотрудник завёл ДРУГОМУ. Раньше они после создания исчезали
        // с его экрана: свой список показывает только собственные задачи, а «Задачи
        // бухгалтеров» — только по своим клиентам. Незакрытые висят все, выполненные —
        // ещё ASSIGNED_DONE_DAYS дней, чтобы поручивший успел увидеть результат.
        $assignedDoneFrom = $today->subDays(self::ASSIGNED_DONE_DAYS)->startOfDay();

        $assignedTasks = BuhAdhocTask::where('created_by', $employee->id)
            ->where('employee_id', '!=', $employee->id)
            ->where(fn ($q) => $q
                ->where('status', '!=', 'completed')
                ->orWhere('completed_at', '>=', $assignedDoneFrom))
            ->with(['client:id,name', 'employee:id,full_name'])
            ->get()
            ->map(fn (BuhAdhocTask $a) => $this->assignedRow($a, $todayStr))
            ->sortBy([
                fn ($a, $b) => ($a['status'] === 'completed' ? 1 : 0) <=> ($b['status'] === 'completed' ? 1 : 0), // закрытые вниз
                fn ($a, $b) => ($a['due_date'] ?? '9999') <=> ($b['due_date'] ?? '9999'),                        // ближний срок выше
            ])
            ->values()
            ->all();

        // Сигнал на самой вкладке: работа, за которой нужно проследить.
        $assignedAlertCount = collect($assignedTasks)
            ->filter(fn ($t) => $t['is_overdue'] || $t['status'] === 'pending')
            ->count();

        $assignedDoneDays = self::ASSIGNED_DONE_DAYS;

        // Работающие сотрудники — для назначения произвольной задачи (по умолчанию текущий)
        $employees = Employee::assignable()
            ->orderBy('full_name')
            ->get(['id', 'full_name']);

        // Каталог услуг для создания задачи «из каталога». Кроме названия отдаём описание
        // и подпункты: форма показывает их сразу при выборе, а в задачу они уедут снимком.
        // Ещё отдаём срок в днях у БП «по запросу» — по нему форма сама подставляет дату.
        $catalog = Service::roots()->active()->ordered()
            ->with('children:id,parent_id,name,sort_order')
            ->get(['id', 'name', 'description', 'periodicity', 'deadline_days', 'requires_document'])
            ->map(fn ($s) => [
                'id'            => $s->id,
                'name'          => $s->name,
                'description'   => $s->description,
                // По нему форма выставляет тумблер «Документ обязателен для закрытия».
                'requires_document' => (bool) $s->requires_document,
                'on_request'    => $s->isOnRequest(),
                'deadline_days' => $s->deadline_days,
                'items'         => $s->children->sortBy('sort_order')->pluck('name')->values()->all(),
            ])
            ->values()->toArray();

        // Вопросы автоаудита к этому сотруднику: строками вверху списка. Только при флаге фирмы.
        // Это главная рабочая страница: если с данными автоаудита что-то не так, она должна
        // открыться без вопросов, а не упасть. Сбой уходит в журнал.
        $auditQuestions = [];

        try {
            if (AutoAuditQuestions::enabled()) {
                $questions      = app(AutoAuditQuestions::class);
                $mine           = $questions->forEmployee($employee);
                $links          = SourceDocumentLinks::for($mine->pluck('result'));
                $auditQuestions = $mine->map(fn (array $q) => $questions->toFront($q, $links))->values()->all();
            }
        } catch (\Throwable $e) {
            report($e);
            $auditQuestions = [];
        }

        return view('buhtasks.index', compact('year', 'month', 'employee', 'tasks', 'allClients', 'employeeClients', 'reminders', 'reminderCounts', 'completedDays', 'employees', 'catalog', 'hasTeam', 'assignedTasks', 'assignedAlertCount', 'assignedDoneDays', 'auditQuestions'));
    }

    /**
     * Задачи бухгалтеров по моим клиентам: строки для тумблера «Задачи бухгалтеров».
     * Отдельным запросом, а не вместе со страницей: у главбуха на всю фирму это треть
     * времени страницы, а тумблер включают не каждый раз. Только то, что сейчас «у
     * бухгалтера»: не начато, в работе, на паузе, на доработке. Сданное на проверку уже
     * в моём списке, выполненное во вкладке «Выполненные».
     */
    public function teamTab(): JsonResponse
    {
        $employee    = auth('employee')->user();
        $myClientIds = Client::where('responsible_employee_id', $employee->id)->pluck('id');

        if ($myClientIds->isEmpty()) {
            return response()->json(['teamTasks' => [], 'teamMembers' => []]);
        }

        $today         = CarbonImmutable::now()->startOfDay();
        $teamScope     = fn ($q) => $q->whereIn('client_id', $myClientIds);
        $employeeNames = Employee::pluck('full_name', 'id');

        // Строкам бухгалтеров документы не нужны: по чужой задаче видна только стадия.
        $clients = $this->estimateClients(fn ($q) => $q->whereIn('id', $myClientIds));
        $logs    = $this->slotLogs($teamScope, $today, withDocuments: false);
        $rows    = $this->plannedRows($employee, $clients, $logs, $this->estimateServices($clients), $employeeNames, $today, true);

        // Внеплановые задачи команды: в тот же набор для главбуха, по моим клиентам,
        // кто бы ни делал. Задачи бухгалтера по чужим клиентам и без клиента сюда не идут.
        if ($myClientIds->isNotEmpty()) {
            $teamAdhocs = BuhAdhocTask::where('employee_id', '!=', $employee->id)
                ->where($teamScope)
                ->whereIn('status', ['pending', 'running', 'paused', 'rework'])
                ->with('client:id,name')
                ->get();
            foreach ($teamAdhocs as $a) {
                $adhocDate = $a->due_day
                    ? CarbonImmutable::create($a->year, $a->month, min((int) $a->due_day, CarbonImmutable::create($a->year, $a->month, 1)->daysInMonth))
                    : null;
                $rows[] = [
                    'uid'              => 'team_adhoc_' . $a->id,
                    'type'             => 'adhoc',
                    'is_custom'        => true,
                    'client_id'        => $a->client_id,
                    'client_name'      => $a->client?->name,
                    'year'             => $a->year,
                    'month'            => $a->month,
                    'name'             => $a->name,
                    'branch_label'     => null,
                    'periodicity'      => null,
                    'reporting_period' => null,
                    'due_date'         => $adhocDate?->toDateString(),
                    'status'           => $a->status,
                    'doer_id'          => $a->employee_id,
                    'doer_name'        => $employeeNames->get($a->employee_id),
                    'employee_comment' => $a->employee_comment,
                ];
            }
        }

        // Бухгалтеры для воронки «Исполнитель» (только те, у кого сейчас есть задачи)
        $teamMembers = collect($rows)
            ->map(fn ($t) => ['id' => $t['doer_id'], 'name' => $t['doer_name']])
            ->unique('id')
            ->sortBy('name')
            ->values()
            ->toArray();

        return response()->json(['teamTasks' => $rows, 'teamMembers' => $teamMembers]);
    }

    /**
     * Вкладка «Выполненные»: история за COMPLETED_HISTORY_DAYS дней, только чтение.
     * Грузится при открытии вкладки: это треть времени страницы и половина её веса,
     * а заходят сюда не каждый раз.
     *
     * Только корневые логи: подпункт — не самостоятельная задача, а галочка внутри своей
     * (то же правило, что в ClientTaskHistory). Иначе каждая отмеченная галочка вставала
     * во «Выполненных» отдельной строкой рядом со своим же БП.
     */
    public function completedTab(): JsonResponse
    {
        $employee      = auth('employee')->user();
        $today         = CarbonImmutable::now()->startOfDay();
        $historyFrom   = $today->subDays(self::COMPLETED_HISTORY_DAYS)->startOfDay();
        $myClientIds   = Client::where('responsible_employee_id', $employee->id)->pluck('id');
        $employeeNames = Employee::pluck('full_name', 'id');

        $rootLogs = fn ($q) => $q
            ->whereHas('estimateItem', fn ($i) => $i->whereNull('parent_id'))
            ->with(['estimateItem.service', 'estimateItem.children.service', 'client:id,name', 'documents']);

        $ownPlanned = BuhTaskLog::where('employee_id', $employee->id)
            ->where('status', 'completed')
            ->whereNotNull('completed_at')
            ->where('completed_at', '>=', $historyFrom)
            ->tap($rootLogs)
            ->get();

        // Передал задачу другому, успев начать: строка во «Выполненных» с пометкой, кому.
        // Без неё работа прежнего исполнителя пропадала без следа. Дата строки — дата передачи.
        $handedPlanned = BuhTaskLog::where('employee_id', $employee->id)
            ->where('status', BuhTaskLog::STATUS_HANDED)
            ->where('handed_at', '>=', $historyFrom)
            ->tap($rootLogs)
            ->get();

        // Выполненные задачи бухгалтеров по моим клиентам: с пометкой исполнителя (doer_name).
        // Заметка бухгалтера видна, но не редактируется (comment_url = null — чужая заметка).
        $teamPlanned = $myClientIds->isEmpty() ? collect() : BuhTaskLog::where('employee_id', '!=', $employee->id)
            ->whereIn('client_id', $myClientIds)
            ->where('status', 'completed')
            ->whereNotNull('completed_at')
            ->where('completed_at', '>=', $historyFrom)
            ->tap($rootLogs)
            ->get();

        // Подпункты строк: их отметки лежат отдельными логами того же периода.
        $childLogs = $this->childSlotLogs($ownPlanned->concat($handedPlanned)->concat($teamPlanned));

        $adhocRow = fn (BuhAdhocTask $a) => [
            'type'         => 'adhoc',
            'name'         => $a->name,
            'client_id'    => $a->client_id, // фильтр вкладки «Выполненные»
            'client_name'  => $a->client?->name ?? '—',
            'completed_at' => $a->completed_at->toIso8601String(),
            'employee_comment' => $a->employee_comment,
            'elapsed_seconds'   => $this->calcElapsed($a),
            'description'       => $a->description,
            'comment'          => null,
            'periodicity'      => null,
            // У внеплановых отчётного периода нет — в колонке прочерк
            'reporting_period' => null,
            'due_date'         => null,
            'allows_quantity'  => false,
            'quantity'         => 1,
            'actual_quantity'  => null,
            'requires_document' => false,
            'documents'        => $this->docs($a),
            'clarification'    => $a->clarification,
            'children'         => $a->checklistForView(),
        ];

        $doneAdhoc = fn () => BuhAdhocTask::where('status', 'completed')
            ->whereNotNull('completed_at')
            ->where('completed_at', '>=', $historyFrom)
            ->with('client:id,name', 'documents');

        $ownAdhoc  = $doneAdhoc()->where('employee_id', $employee->id)->get();
        $teamAdhoc = $myClientIds->isEmpty() ? collect() : $doneAdhoc()
            ->where('employee_id', '!=', $employee->id)
            ->whereIn('client_id', $myClientIds)
            ->get();

        $completed = $ownPlanned->map(fn ($l) => $this->completedPlannedRow($l, $childLogs, $today))
            ->concat($handedPlanned->map(fn ($l) => [
                'id'             => 'handed_' . $l->id,
                'completed_at'   => $l->handed_at->toIso8601String(),
                'handed_to_name' => $employeeNames->get($l->handed_to_id) ?? 'другому сотруднику',
                'comment_url'    => null, // задача уже не его: заметку не правит
            ] + $this->completedPlannedRow($l, $childLogs, $today)))
            ->concat($ownAdhoc->map(fn ($a) => [
                'id'          => 'adhoc_' . $a->id,
                'comment_url' => route('buhtasks.adhoc.comment', $a->id),
            ] + $adhocRow($a)))
            ->concat($teamPlanned->map(fn ($l) => [
                'id'          => 'team_log_' . $l->id,
                'doer_id'     => $l->employee_id, // фильтр «исполнитель» во «Выполненных»
                'doer_name'   => $employeeNames->get($l->employee_id),
                'comment_url' => null,
            ] + $this->completedPlannedRow($l, $childLogs, $today)))
            ->concat($teamAdhoc->map(fn ($a) => [
                'id'          => 'team_adhoc_' . $a->id,
                'doer_id'     => $a->employee_id,
                'doer_name'   => $employeeNames->get($a->employee_id),
                'comment_url' => null,
            ] + $adhocRow($a)))
            ->sortByDesc('completed_at')->values()->toArray();

        return response()->json(['completed' => $completed]);
    }

    /**
     * Клиенты со сметой (одна на клиента) и всем, что нужно обходу сметы в plannedRows.
     * $scope сужает, чьи клиенты: свои для страницы, мои компании для тумблера бухгалтеров.
     */
    private function estimateClients(callable $scope): Collection
    {
        return Client::query()
            ->where($scope)
            ->with([
                'clientStatus',
                'serviceSchedules',
                'pastSchedules',
                'estimates' => fn($q) => $q
                    ->with(['rootItems' => fn($q) => $q
                        ->whereNull('parent_id')
                        ->with('children.service')
                        ->orderBy('sort_order'),
                    ]),
            ])
            ->whereHas('estimates', fn($q) => $q
                ->whereHas('rootItems', fn($q2) => $q2->whereNull('parent_id')))
            ->orderBy('name')
            ->get();
    }

    /** БП позиций смет: нужны их методы расписания. Одним запросом на всех клиентов. */
    private function estimateServices(Collection $clients): Collection
    {
        $serviceIds = $clients
            ->flatMap(fn ($c) => $c->estimates->first()?->rootItems ?? collect())
            ->pluck('service_id')->filter()->unique()->values();

        return $serviceIds->isNotEmpty()
            ? Service::whereIn('id', $serviceIds)->with('pastSchedules')->get()->keyBy('id')
            : collect();
    }

    /**
     * Логи плановых задач, ключ — «слот»: year-month-item + дата для weekly (due_date),
     * иначе пусто. Так weekly-вхождения в одном месяце различаются, а помесячные логи
     * (due_date = NULL) матчатся помесячно. Ограничиваем годом окна просрочки (6 месяцев
     * назад): старые логи всё равно не запрашиваются.
     */
    private function slotLogs(callable $scope, CarbonImmutable $today, bool $withDocuments = true): Collection
    {
        return BuhTaskLog::where($scope)
            ->where('year', '>=', $today->subMonths(6)->year)
            ->when($withDocuments, fn ($q) => $q->with('documents'))
            ->get()
            ->groupBy(fn ($l) => self::slotKey($l));
    }

    /** Логи подпунктов к строкам «Выполненных», по слотам, как в slotLogs. */
    private function childSlotLogs(Collection $parents): Collection
    {
        $childIds = $parents
            ->flatMap(fn (BuhTaskLog $l) => $l->estimateItem?->children->pluck('id') ?? [])
            ->unique()->values();

        if ($childIds->isEmpty()) {
            return collect();
        }

        return BuhTaskLog::whereIn('estimate_item_id', $childIds)
            ->whereIn('year', $parents->pluck('year')->unique()->values())
            ->with('documents')
            ->get()
            ->groupBy(fn ($l) => self::slotKey($l));
    }

    private static function slotKey(BuhTaskLog $l): string
    {
        return $l->year . '-' . $l->month . '-' . $l->estimate_item_id
            . ($l->due_date ? '-' . $l->due_date->toDateString() : '');
    }

    /**
     * Показывать ли тумблер «Задачи бухгалтеров»: на моих клиентах есть БП другого
     * исполнителя или незакрытое внеплановое бухгалтера. Без подсчёта строк, это дёшево.
     * Задач в работе может и не оказаться (всё сдано), тогда тумблер сам спрячется,
     * загрузив пустой набор.
     */
    private function hasTeam(Employee $employee, Collection $clients, Collection $myClientIds): bool
    {
        if ($myClientIds->isEmpty()) {
            return false;
        }

        $teamItem = $clients->contains(fn (Client $c) => (int) $c->responsible_employee_id === $employee->id
            && ($c->estimates->first()?->rootItems ?? collect())
                ->contains(fn (EstimateItem $i) => $i->assignee_id && (int) $i->assignee_id !== $employee->id));

        return $teamItem || BuhAdhocTask::where('employee_id', '!=', $employee->id)
            ->whereIn('client_id', $myClientIds)
            ->whereIn('status', ['pending', 'running', 'paused', 'rework'])
            ->exists();
    }

    /**
     * Плановые задачи из сметы: реальные даты срока от старта обслуживания клиента до +30
     * дней. $team = false: мои строки основного списка; true: задачи бухгалтеров по моим
     * клиентам (исполнитель позиции не я, ответственный клиента я).
     *
     * Правила активного списка:
     *  - просроченные невыполненные — показываем ВСЕ, пока не закроют;
     *  - предстоящие — на 30 дней вперёд от сегодня;
     *  - выполненные — только в день закрытия (сегодня), дальше уходят во вкладку «Выполненные».
     */
    private function plannedRows(Employee $employee, Collection $clients, Collection $logs, Collection $services, Collection $employeeNames, CarbonImmutable $today, bool $team): array
    {
        $horizonEnd    = $today->addDays(30)->endOfDay();
        $curStart      = $today->startOfMonth();
        $year          = $curStart->year;
        $month         = $curStart->month;
        $curMonthIdx   = $year * 12 + $month; // для отсечения будущих месяцев в списке
        $backlogCutoff = CarbonImmutable::parse(self::BACKLOG_CUTOFF)->startOfDay(); // просрочку раньше июля 2026 не показываем

        // Слоты логов по позиции сметы: ключ слота «год-месяц-позиция[-дата]».
        $slotsByItem = $logs->keys()->groupBy(fn (string $key) => (int) explode('-', $key)[2]);

        $rows = [];
        foreach ($clients as $client) {
            $estimate = $client->estimates->first();
            $items = $estimate?->rootItems ?? collect();
            $overrides = $client->serviceSchedules->keyBy('service_id');
            $past      = $client->pastSchedules->groupBy('service_id');

            // Просрочку показываем только за последние 6 месяцев (единая логика с воркером напоминаний),
            // но не раньше старта обслуживания клиента, не раньше отсечки backlog (июль 2026)
            // и не раньше начала генерации по смете (месяц её создания — холостой).
            $lookbackStart = $today->subMonths(6);
            if ($backlogCutoff->gt($lookbackStart)) {
                $lookbackStart = $backlogCutoff;
            }
            if ($client->service_start_date) {
                $serviceStart = CarbonImmutable::parse($client->service_start_date)->startOfDay();
                if ($serviceStart->gt($lookbackStart)) {
                    $lookbackStart = $serviceStart;
                }
            }
            if ($estimate && $estimate->tasksStartFrom()->gt($lookbackStart)) {
                $lookbackStart = $estimate->tasksStartFrom();
            }
            // Клиент вернулся в работу после перерыва: задачи считаем с даты возврата.
            // За месяцы, когда его не обслуживали, на экране не должно быть ничего.
            if ($resumedFrom = $client->tasksStartFrom()) {
                if ($resumedFrom->gt($lookbackStart)) {
                    $lookbackStart = $resumedFrom;
                }
            }

            // Верхняя граница — конец обслуживания, если он назначен. У действующих
            // клиентов дата пуста, и окно остаётся прежним.
            $clientHorizon = $horizonEnd;
            if ($serviceEnd = $client->serviceEndsAt()) {
                if ($serviceEnd->lt($clientHorizon)) {
                    $clientHorizon = $serviceEnd;
                }
            }

            foreach ($items as $item) {
                // Исполнитель позиции: assignee_id, при пустом — ответственный клиента.
                // Свои БП идут в основной список; в набор «задачи бухгалтеров» идут БП моих
                // клиентов, кто бы их ни делал.
                $effectiveAssignee = (int) ($item->assignee_id ?? $client->responsible_employee_id);
                $isMine = $effectiveAssignee === $employee->id;
                $isTeam = !$isMine && $effectiveAssignee !== 0
                    && (int) $client->responsible_employee_id === $employee->id;
                // Свои строки и строки бухгалтеров считаются разными запросами страницы.
                if ($team ? !$isTeam : !$isMine) {
                    continue;
                }

                $service  = $item->service_id ? $services->get($item->service_id) : null;
                $override = $service ? $overrides->get($item->service_id) : null;
                // Своя граница позиции: БП, добавленный в смету в середине месяца,
                // начинает работать со следующего — иначе он тут же выдал бы просрочку
                // за срок, который в этом месяце уже прошёл. У позиций, заведённых до
                // появления границы, и у разовых доп. услуг она пуста.
                $itemFloor = $lookbackStart;
                if ($addedFrom = $item->tasksStartFrom()) {
                    $itemFloor = $addedFrom->gt($itemFloor) ? $addedFrom : $itemFloor;
                }

                // Верхняя граница позиции: БП у клиента закончился (сменился режим
                // налогообложения, отказались от услуги). Новых задач после неё нет,
                // а всё, что было до, остаётся на месте — и выполненное, и просроченное.
                $itemCeiling = $clientHorizon;
                if ($closedAt = $item->tasksEndAt()) {
                    $itemCeiling = $closedAt->lt($itemCeiling) ? $closedAt : $itemCeiling;
                }

                $occurrences = $this->occurrences(
                    $item, $service, $override, $service ? $past->get($item->service_id) : null, $itemFloor, $itemCeiling, $curStart,
                    $slotsByItem->get($item->id, collect()), $logs, $isTeam ? $effectiveAssignee : $employee->id, $lookbackStart, $curMonthIdx,
                );

                foreach ($occurrences as [$wy, $wm, $dueDateStr, $dueDay, $dueObj, $slot, $kind]) {
                    // Слот: для weekly различаем вхождения по дате; для остальных — помесячно (пусто).
                    $slotKey = $slot ? '-' . $slot : '';

                    // Задача бухгалтера: в набор для главбуха попадает только то, что сейчас
                    // «у бухгалтера» — не начатое, в работе, на паузе или на доработке.
                    // Выполненные — этап 2 (вкладка «Выполненные»), review уже в основном списке.
                    if ($isTeam) {
                        $tLog    = $this->logForEmployee($logs->get($wy . '-' . $wm . '-' . $item->id . $slotKey), $effectiveAssignee);
                        $tStatus = $tLog?->status ?? 'pending';
                        // Кто реально делает: исполнитель лога, если он уже заведён (после
                        // переназначения прошлый период мог остаться за прежним бухгалтером).
                        $tDoer   = (int) ($tLog?->employee_id ?? $effectiveAssignee);
                        if (!in_array($tStatus, ['pending', 'running', 'paused', 'rework'], true)) {
                            continue;
                        }
                        if ($wy * 12 + $wm > $curMonthIdx) {
                            continue; // будущие месяцы скрываем, как и в основном списке
                        }
                        $rows[] = [
                            'uid'              => 'team_' . $item->id . '_' . $wy . '_' . $wm . ($slot ? '_' . $slot : ''),
                            'type'             => 'planned',
                            'client_id'        => $client->id,
                            'client_name'      => $client->name,
                            'year'             => $wy,
                            'month'            => $wm,
                            'name'             => $item->name,
                            'branch_label'     => $item->branch_label,
                            'periodicity'      => $item->periodicity,
                            'reporting_period' => Service::reportingPeriodLabel($kind, $dueObj, $today->year),
                            'due_date'         => $dueDateStr,
                            'status'           => $tStatus,
                            'doer_id'          => $tDoer,
                            'doer_name'        => $employeeNames->get($tDoer),
                            'employee_comment' => $tLog?->employee_comment,
                        ];
                        continue;
                    }

                    $log = $this->logForEmployee($logs->get($wy . '-' . $wm . '-' . $item->id . $slotKey), $employee->id);
                    $status = $log?->status ?? 'pending';

                    // Фильтр видимости в активном списке:
                    if ($status === 'completed') {
                        // Выполненные скрыты из списка (visibleTasks), но остаются в наборе —
                        // чтобы считаться в прогрессе месяца и в «Все компании», если закрыты
                        // в ТЕКУЩЕМ месяце. Закрытые в прошлых месяцах из набора уходят.
                        $completedThisMonth = $log?->completed_at
                            && $log->completed_at->year === $year && $log->completed_at->month === $month;
                        if (!$completedThisMonth) {
                            continue;
                        }
                    } elseif ($wy * 12 + $wm > $curMonthIdx) {
                        // показываем только текущий месяц и все просроченные (прошлые месяцы);
                        // будущие месяцы скрываем, чтобы не засорять список
                        continue;
                    }
                    // позиции без даты (ручные без срока) — показываем как текущую задачу

                    $rows[] = [
                        'uid'             => 'planned_' . $item->id . '_' . $wy . '_' . $wm . ($slot ? '_' . $slot : ''),
                        'type'            => 'planned',
                        'item_id'         => $item->id,
                        'slot'            => $slot, // weekly → дата вхождения, иначе null (передаётся при создании лога)
                        'client_id'       => $client->id,
                        'client_name'     => $client->name,
                        'year'            => $wy,
                        'month'           => $wm,
                        'log_id'          => $log?->id,
                        'name'            => $item->name,
                        'branch_label'    => $item->branch_label,
                        'service_group'   => $service?->service_group, // для сортировки чеклиста по группе
                        'cost'            => (float) $item->total,
                        'periodicity'     => $item->periodicity,
                        'reporting_period' => Service::reportingPeriodLabel($kind, $dueObj, $today->year),
                        'due_day'         => $dueDay,
                        'due_date'        => $dueDateStr,
                        'comment'         => $service?->comment,
                        'description'     => $service?->description,
                        'status'          => $log?->status ?? 'pending',
                        'elapsed_seconds' => $this->calcElapsed($log),
                        // Кто работал над задачей до меня (запись «Передана»): строка «До вас» в карточке.
                        'handed_before'   => $this->handedBefore($logs->get($wy . '-' . $wm . '-' . $item->id . $slotKey), $employeeNames),
                        'review_comment'  => $log?->review_comment,
                        'employee_comment' => $log?->employee_comment,
                        'quantity'         => (int) $item->quantity,
                        'allows_quantity'  => (bool) ($service?->allows_quantity),
                        'actual_quantity'  => $log?->actual_quantity,
                        'requires_document' => (bool) ($service?->requires_document),
                        // Эталонный БП: к его задачам принимаем только машиночитаемые форматы,
                        // и выбор файла сразу сужаем — иначе человек узнает об отказе после загрузки.
                        'autoaudit' => (bool) ($service?->reference_id),
                        'documents'        => $log ? $this->docs($log) : [],
                        'force_closed'        => (bool) ($log?->force_closed),
                        'force_close_comment' => $log?->forceCloseNote(),
                        'children'        => $item->children->map(function ($child) use ($logs, $wy, $wm, $slotKey, $slot, $employee) {
                            $childLog = $this->logForEmployee($logs->get($wy . '-' . $wm . '-' . $child->id . $slotKey), $employee->id);

                            return [
                                'id'                 => $child->id,
                                'log_id'             => $childLog?->id,
                                'name'               => $child->name,
                                'status'             => $childLog?->status ?? 'pending',
                                'review_comment'     => $childLog?->review_comment,
                                'quantity'           => (int) $child->quantity,
                                'allows_quantity'    => (bool) ($child->service?->allows_quantity),
                                'actual_quantity'    => $childLog?->actual_quantity,
                                'requires_document'  => (bool) ($child->service?->requires_document),
                                'documents'          => $childLog ? $this->docs($childLog) : [],
                            ];
                        })->values(),
                    ];
                }
            }
        }

        return $rows;
    }

    /**
     * Экземпляры задачи позиции: [год, месяц, срок 'Y-m-d'|null, день срока|null, срок|null, слот|null, kind|null].
     * Слот: дата для weekly, иначе null (помесячный).
     *
     * Сначала по расписанию. Потом начатая работа, у которой срока в расписании больше нет:
     * расписание поменяли, БП перевели на «По запросу», строку закрыли. Такая задача в работе,
     * на паузе или на доработке остаётся в списке, пока её не закроют, иначе она пропадает
     * с экрана, а «Закрытие месяца» продолжает её ждать (Сан Планет Органик, 14.12.2026).
     */
    private function occurrences(
        EstimateItem $item, ?Service $service, $override, ?Collection $past,
        CarbonImmutable $itemFloor, CarbonImmutable $itemCeiling, CarbonImmutable $curStart,
        Collection $itemSlots, Collection $logs, int $doerId, CarbonImmutable $lookbackStart, int $curMonthIdx,
    ): array {
        $occurrences = [];
        if ($service) {
            // Окно клиента пересекаем с рабочим периодом самого БП: у архивного
            // он закрыт концом месяца архивации, у вернувшегося — открыт началом
            // месяца после возврата. У действующих БП обе границы пусты.
            [$bpFrom, $bpTo] = $service->workPeriod();
            $itemStart = $bpFrom && $bpFrom->gt($itemFloor) ? $bpFrom : $itemFloor;
            $itemEnd   = $bpTo && $bpTo->lt($itemCeiling) ? $bpTo : $itemCeiling;

            foreach ($itemEnd->lt($itemStart) ? [] : $service->duesForClient($override, $past, $itemStart, $itemEnd) as [$due, $kind]) {
                $occurrences[] = [$due->year, $due->month, $due->toDateString(), (int) $due->day, $due, $kind === 'weekly' ? $due->toDateString() : null, $kind];
            }
        }

        // «Расписания нет» спрашиваем на текущий месяц. У «По запросу» оно есть, но дат ноль,
        // и это то, что нужно: такая задача заводится руками из каталога, сама не появляется.
        $unplanned = empty($service?->scheduleForClientOn($override, $past, $curStart)['periodicity']);
        if ($unplanned && $curStart->gte($itemFloor) && $curStart->lte($itemCeiling)) {
            // Позиции без расписания — задача текущего месяца. В холостой месяц
            // (смета только что заведена) их тоже не показываем.
            $dueDay = $item->due_day ? min((int) $item->due_day, $curStart->daysInMonth) : null;
            $dueObj = $dueDay ? $curStart->day($dueDay) : null;
            $occurrences[] = [$curStart->year, $curStart->month, $dueObj?->toDateString(), $item->due_day ? (int) $item->due_day : null, $dueObj, null, null];
        }

        $taken = [];
        foreach ($occurrences as [$wy, $wm, , , , $slot]) {
            $taken[$wy . '-' . $wm . '-' . $item->id . ($slot ? '-' . $slot : '')] = true;
        }

        $fromIdx = $lookbackStart->year * 12 + $lookbackStart->month;
        $toIdx   = min($curMonthIdx, $itemCeiling->year * 12 + $itemCeiling->month);

        foreach ($itemSlots as $key) {
            if (isset($taken[$key])) {
                continue;
            }

            $log = $this->logForEmployee($logs->get($key), $doerId);
            $idx = $log ? (int) $log->year * 12 + (int) $log->month : 0;

            if (!$log || !in_array($log->status, ['running', 'paused', 'rework'], true) || $idx < $fromIdx || $idx > $toIdx) {
                continue;
            }

            $due  = $log->due_date ? CarbonImmutable::parse($log->due_date) : null;
            $was  = $service?->scheduleForClientOn($override, $past, $due ?? CarbonImmutable::create((int) $log->year, (int) $log->month, 1));
            $kind = Service::kindForPeriodicity($was['periodicity'] ?? null);
            $occurrences[] = [(int) $log->year, (int) $log->month, $due?->toDateString(), $due ? (int) $due->day : null, $due, $due?->toDateString(), $kind];
        }

        return $occurrences;
    }

    // =============================================
    // ВОПРОСЫ АВТОАУДИТА
    // =============================================

    /** Бухгалтер объясняет, почему так. Текст уходит руководителю на страницу автоаудита. */
    public function explainAuditQuestion(Request $request, AutoAuditFinding $finding)
    {
        $data = $request->validate([
            'result_id' => ['required', 'integer'],
            'body'      => ['required', 'string', 'max:2000'],
        ], ['body.required' => 'Напишите объяснение']);

        $question = $this->auditQuestion($finding, (int) $data['result_id']);

        if (!$question) {
            return $this->staleAuditQuestion();
        }

        $this->answerAuditQuestion($question, AutoAuditFindingMessage::EXPLAINED, trim($data['body']));

        return response()->json(['success' => true]);
    }

    /**
     * Бухгалтер заменил файл или приложил недостающий, прямо из вопроса.
     *
     * Задача остаётся закрытой: ни статус, ни дата выполнения не меняются. Возврат на
     * доработку сдвинул бы дату и записал бы задачу в опоздавшие, хотя сдана она вовремя.
     * Заменяются только файлы, на которые смотрела проверка; остальные файлы задачи на месте.
     * Проверит новый файл следующий прогон.
     */
    public function fixAuditQuestion(Request $request, AutoAuditFinding $finding)
    {
        $request->validate([
            'result_id' => ['required', 'integer'],
            'log_id'    => ['required', 'integer'],
        ]);

        $question = $this->auditQuestion($finding, (int) $request->input('result_id'));

        if (!$question) {
            return $this->staleAuditQuestion();
        }

        /** @var BuhTaskLog|null $log */
        $log = $question['fixable']->firstWhere('id', (int) $request->input('log_id'));
        abort_unless($log, 403);

        $request->validate([
            'file' => $this->documentFileRules(service: $log->estimateItem?->service),
        ], [
            'file.required' => 'Выберите файл',
            'file.file'     => 'Не удалось прочитать файл — возможно, он превышает лимит сервера',
            'file.max'      => 'Файл не должен превышать 40 МБ',
        ]);

        $replacedIds = collect($question['result']->sources ?? [])
            ->where('log_id', $log->id)
            ->pluck('document_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->all();

        // Окно вопроса шлёт, какой именно файл заменить: у задачи их бывает несколько, и у
        // филиалов это разные формы. Без него (страница открыта до выкатки) заменяем, как
        // раньше, все файлы задачи из этой строки.
        if ($request->filled('document_id')) {
            $documentId = (int) $request->input('document_id');

            if (!in_array($documentId, $replacedIds, true)) {
                return $this->staleAuditQuestion();
            }

            $replacedIds = [$documentId];
        }

        $replaced = $log->documents()->whereIn('id', $replacedIds)->get();

        if ($log->documents()->count() - $replaced->count() >= self::MAX_DOCUMENTS) {
            return response()->json([
                'success' => false,
                'message' => 'Не больше ' . self::MAX_DOCUMENTS . ' документов на задачу',
            ], 422);
        }

        $document = $this->storeTaskDocument($log, $request->file('file'));

        foreach ($replaced as $old) {
            Storage::disk('local')->delete($old->path);
            $old->delete();
        }

        $body = $replaced->isEmpty()
            ? "Приложил «{$document->name}»"
            : 'Заменил ' . $replaced->map(fn ($d) => "«{$d->name}»")->join(', ') . " на «{$document->name}»";

        $this->answerAuditQuestion($question, AutoAuditFindingMessage::FIXED, $body);

        // Тот же файл часто стоит и в других вопросах: №1 и №3 берут одну ведомость и один
        // отчёт. Они тоже ждут следующей проверки, иначе в них осталась бы ссылка на удалённый
        // файл, а повторная «замена» добавила бы файл второй раз.
        $alsoFixed = app(AutoAuditQuestions::class)->open()
            ->filter(fn (array $q) => $q['finding']->id !== $finding->id
                && in_array($log->id, AutoAuditQuestions::logIds($q['result']), true))
            ->each(fn (array $q) => $this->answerAuditQuestion($q, AutoAuditFindingMessage::FIXED, $body . ' (в другом вопросе по той же задаче)'))
            ->map(fn (array $q) => $q['finding']->id)
            ->values()
            ->all();

        return response()->json(['success' => true, 'also_fixed' => $alsoFixed]);
    }

    /**
     * Вопрос, на который этот сотрудник вправе ответить. null, если вопрос уже закрыт или
     * строка сменилась после загрузки страницы: ответ относился бы к другому итогу.
     */
    private function auditQuestion(AutoAuditFinding $finding, int $resultId): ?array
    {
        abort_unless(AutoAuditQuestions::enabled(), 404);

        $employee  = auth('employee')->user();
        $questions = app(AutoAuditQuestions::class);
        $question  = $questions->open()->first(fn (array $q) => $q['finding']->id === $finding->id);

        if (!$question) {
            return null;
        }

        abort_unless(in_array((int) $employee->id, $questions->executors($question), true), 403);

        if ($question['result']->id !== $resultId) {
            return null;
        }

        return $question + ['fixable' => $questions->fixable($question, $employee)];
    }

    private function answerAuditQuestion(array $question, string $kind, string $body): void
    {
        $question['finding']->addMessage([
            'result_id'   => $question['result']->id,
            'employee_id' => auth('employee')->id(),
            'by_vendor'   => Impersonation::isActive(),
            'kind'        => $kind,
            'body'        => $body,
        ]);
    }

    private function staleAuditQuestion()
    {
        return response()->json([
            'success' => false,
            'stale'   => true,
            'message' => 'Проверка уже прошла заново, и вопрос изменился. Обновите страницу',
        ], 409);
    }

    // =============================================
    // НАПОМИНАНИЯ О СРОКАХ (TaskReminder)
    // =============================================

    public function completeReminder(TaskReminder $reminder)
    {
        $this->authorizeReminder($reminder);

        $reminder->update([
            'status'       => TaskReminder::STATUS_DONE,
            'completed_at' => now(),
            'completed_by' => auth('employee')->id(),
        ]);

        return response()->json(['success' => true]);
    }

    public function reopenReminder(TaskReminder $reminder)
    {
        $this->authorizeReminder($reminder);

        $reminder->update([
            'status'       => TaskReminder::STATUS_PENDING,
            'completed_at' => null,
            'completed_by' => null,
        ]);

        return response()->json(['success' => true]);
    }

    private function authorizeReminder(TaskReminder $reminder): void
    {
        abort_if($reminder->employee_id !== auth('employee')->id(), 403);
    }

    // =============================================
    // ПЛАНОВЫЕ ЗАДАЧИ (BuhTaskLog)
    // =============================================

    public function getOrCreateLog(Request $request)
    {
        $request->validate([
            'client_id'        => 'required|exists:clients,id',
            'estimate_item_id' => 'required|exists:estimate_items,id',
            'year'             => 'required|integer',
            'month'            => 'required|integer|min:1|max:12',
            'due_date'         => 'nullable|date', // weekly → дата вхождения; иначе null (помесячный слот)
        ]);

        $employee = auth('employee')->user();

        // Ищем лог слота теми же правилами, что и список: если период уже закрыл прежний
        // исполнитель, отдаём его лог, а не заводим второй — иначе закрытое им прошлое
        // снова выглядело бы невыполненным. Свою запись заводим, только если готовой нет.
        $log = $this->logForEmployee(
            BuhTaskLog::where('client_id', $request->client_id)
                ->where('estimate_item_id', $request->estimate_item_id)
                ->where('year', $request->year)
                ->where('month', $request->month)
                ->when($request->due_date,
                    fn ($q) => $q->whereDate('due_date', $request->due_date),
                    fn ($q) => $q->whereNull('due_date'))
                ->get(),
            $employee->id,
        ) ?? BuhTaskLog::create([
            'employee_id'      => $employee->id,
            'client_id'        => $request->client_id,
            'estimate_item_id' => $request->estimate_item_id,
            'year'             => $request->year,
            'month'            => $request->month,
            'due_date'         => $request->due_date,
            'status'           => 'pending',
            'paused_seconds'   => 0,
        ]);

        return response()->json(['success' => true, 'log' => $this->formatLog($log)]);
    }

    public function start(BuhTaskLog $log)
    {
        $this->authorizeLog($log);

        return $this->startClock($log);
    }

    /**
     * Какая задача у меня сейчас идёт: для таймера в шапке на любой странице.
     * Обычно одна; если по старым данным их несколько, показываем последнюю запущенную.
     */
    public function running()
    {
        $employeeId = auth('employee')->id();
        $running = fn (string $model) => $model::where('employee_id', $employeeId)
            ->where('status', 'running')
            ->with('client:id,name')
            ->get();

        $task = $running(BuhTaskLog::class)->load('estimateItem:id,name')
            ->concat($running(BuhAdhocTask::class))
            ->sortByDesc(fn ($t) => $t->resumed_at?->timestamp ?? 0)
            ->first();

        if (!$task) {
            return response()->json(['running' => null]);
        }

        $planned = $task instanceof BuhTaskLog;

        return response()->json(['running' => [
            'type'            => $planned ? 'planned' : 'adhoc',
            'id'              => $task->id,
            'name'            => $planned ? ($task->estimateItem?->name ?? 'Задача') : $task->name,
            'client_name'     => $task->client?->name,
            'elapsed_seconds' => $this->calcElapsed($task),
            'pause_url'       => $planned ? route('buhtasks.logs.pause', $task) : route('buhtasks.adhoc.pause', $task),
            // Завершить прямо из шапки: после паузы задачу иначе приходится искать в списке.
            'complete_url'    => $planned ? route('buhtasks.logs.complete', $task) : route('buhtasks.adhoc.complete', $task),
            // Не закрылась (нет документа, не отмечены подпункты): ведём сразу в карточку задачи.
            'open_url'        => route('buhtasks.index', ['open' => ($planned ? 'planned-' : 'adhoc-') . $task->id]),
        ]]);
    }

    public function pause(BuhTaskLog $log)
    {
        $this->authorizeLog($log);

        if ($log->status !== 'running') {
            return response()->json(['success' => false, 'message' => 'Задача не запущена'], 422);
        }

        $log->bankWorkedTime(now());
        $log->status = 'paused';
        $log->save();

        return response()->json(['success' => true, 'log' => $this->formatLog($log)]);
    }

    public function complete(BuhTaskLog $log)
    {
        $this->authorizeLog($log);

        if ($log->estimateItem?->service?->requires_document && !$log->documents()->exists()) {
            return response()->json([
                'success'            => false,
                'requires_document'  => true,
                'message'            => 'Для завершения задачи нужно прикрепить документ',
            ], 422);
        }

        // Задачу с подпунктами нельзя закрыть, пока все подпункты не выполнены
        $childIds = $log->estimateItem?->children()->pluck('id') ?? collect();
        if ($childIds->isNotEmpty()) {
            // Подпункты считаем по слоту, а не по сотруднику: после переназначения часть
            // галочек могла проставить прежний исполнитель — они остаются в силе.
            $doneChildren = BuhTaskLog::where('client_id', $log->client_id)
                ->where('year', $log->year)
                ->where('month', $log->month)
                ->when($log->due_date,
                    fn ($q) => $q->whereDate('due_date', $log->due_date),
                    fn ($q) => $q->whereNull('due_date'))
                ->whereIn('estimate_item_id', $childIds)
                ->where('status', 'completed')
                ->distinct()
                ->count('estimate_item_id');
            if ($doneChildren < $childIds->count()) {
                return response()->json([
                    'success'            => false,
                    'requires_checklist' => true,
                    'message'            => 'Сначала отметьте все подпункты задачи',
                ], 422);
            }
        }

        $now = now();

        $log->bankWorkedTime($now);

        $needsReview = $this->needsReview($log); // шаг 7.3, условия — в самом методе

        if ($needsReview) {
            $log->status            = 'review';
            $log->review_comment    = null;
            $log->review_started_at = $now; // старт/перезапуск 3-дневного срока проверки
        } else {
            $log->status       = 'completed';
            $log->completed_at = $now;
        }

        // Нормальное закрытие снимает след принудительного (актуально после доработки:
        // задача была force-closed, вернулась с проверки и теперь сдана как положено).
        $log->force_closed        = false;
        $log->force_close_reason  = null;
        $log->force_close_comment = null;

        $log->save();

        return response()->json(
            ['success' => true, 'log' => $this->formatLog($log)]
            + $this->spawnedPayload($this->fireEventTrigger($log))
        );
    }

    /**
     * Принудительное закрытие: в обход требования документа и чеклиста подпунктов,
     * с обязательным комментарием-причиной. Дальше всё как в complete():
     * requires_review → на проверку главбуху, иначе сразу completed.
     */
    public function forceComplete(Request $request, BuhTaskLog $log)
    {
        $this->authorizeLog($log);

        // Причина выбором из списка обязательна: по ней автоаудит решает, считать ли
        // документ нулевым. Комментарий нужен только к «Другое», иначе причины не понять.
        $validated = $request->validate([
            'reason'  => ['required', Rule::in(array_keys(BuhTaskLog::FORCE_REASONS))],
            'comment' => 'nullable|string|max:2000|required_if:reason,' . BuhTaskLog::FORCE_OTHER,
        ], [
            'reason.required'     => 'Выберите, почему задача закрывается без документа',
            'reason.in'           => 'Выберите, почему задача закрывается без документа',
            'comment.required_if' => 'Для «Другое» напишите причину',
        ]);

        $now = now();

        $log->bankWorkedTime($now);

        $log->force_closed        = true;
        $log->force_close_reason  = $validated['reason'];
        $log->force_close_comment = trim((string) ($validated['comment'] ?? '')) ?: null;

        $needsReview = $this->needsReview($log);

        if ($needsReview) {
            $log->status            = 'review';
            $log->review_comment    = null;
            $log->review_started_at = $now;
        } else {
            $log->status       = 'completed';
            $log->completed_at = $now;
        }

        $log->save();

        return response()->json(
            ['success' => true, 'log' => $this->formatLog($log)]
            + $this->spawnedPayload($this->fireEventTrigger($log))
        );
    }

    public function reset(BuhTaskLog $log)
    {
        $this->authorizeLog($log);

        $log->status         = 'pending';
        $log->started_at     = null;
        $log->resumed_at     = null;
        $log->paused_seconds = 0;
        $log->completed_at   = null;
        $log->review_comment = null;
        $log->reviewed_at    = null;
        $log->reviewed_by    = null;
        $log->force_closed        = false;
        $log->force_close_reason  = null;
        $log->force_close_comment = null;
        $log->save();

        return response()->json(['success' => true, 'log' => $this->formatLog($log)]);
    }

    public function updateQuantity(Request $request, BuhTaskLog $log)
    {
        $this->authorizeLog($log);

        // Количество живёт только на основном БП: у подпункта числа нет ни в смете,
        // ни в задаче, он отмечается галочкой.
        if ($log->estimateItem?->parent_id !== null) {
            return response()->json([
                'success' => false,
                'message' => 'Количество указывается у основной задачи, а не у подпункта',
            ], 422);
        }

        $validated = $request->validate([
            'actual_quantity' => ['nullable', 'integer', 'min:0'],
        ]);

        $log->actual_quantity = $validated['actual_quantity'] ?? null;
        $log->save();

        return response()->json(['success' => true, 'log' => $this->formatLog($log)]);
    }

    public function updateComment(Request $request, BuhTaskLog $log)
    {
        $this->authorizeLog($log);

        $validated = $request->validate([
            'employee_comment' => ['nullable', 'string', 'max:5000'],
        ]);

        $log->employee_comment = $validated['employee_comment'] ?: null;
        $log->save();

        return response()->json(['success' => true, 'log' => $this->formatLog($log)]);
    }

    public function uploadDocument(Request $request, BuhTaskLog $log)
    {
        $this->authorizeLog($log);

        $request->validate([
            'file' => $this->documentFileRules(service: $log->estimateItem?->service),
        ], [
            'file.required' => 'Выберите файл',
            'file.file'     => 'Не удалось прочитать файл — возможно, он превышает лимит сервера',
            'file.max'      => 'Файл не должен превышать 40 МБ',
        ]);

        if ($this->documentsLocked($log)) {
            return response()->json([
                'success' => false,
                'message' => 'Нельзя менять документы у закрытой задачи или задачи на проверке',
            ], 422);
        }

        if ($log->documents()->count() >= self::MAX_DOCUMENTS) {
            return response()->json([
                'success' => false,
                'message' => 'Не больше ' . self::MAX_DOCUMENTS . ' документов на задачу',
            ], 422);
        }

        $this->storeTaskDocument($log, $request->file('file'));

        return response()->json(['success' => true, 'log' => $this->formatLog($log)]);
    }

    /** Положить файл в папку задачи. Имя с меткой времени: одноимённый файл не затрёт прежний. */
    private function storeTaskDocument(BuhTaskLog $log, UploadedFile $file): BuhTaskDocument
    {
        $originalName = $file->getClientOriginalName();
        $extension    = $file->getClientOriginalExtension();
        $safeName     = pathinfo($originalName, PATHINFO_FILENAME) . '_' . time() . '.' . $extension;
        $path         = $file->storeAs('buh_task_documents/' . $log->id, $safeName, 'local');

        return $log->documents()->create(['path' => $path, 'name' => $originalName]);
    }

    /** Удаление прикреплённого документа — пока задача не закрыта и не на проверке. */
    public function deleteDocument(BuhTaskLog $log, BuhTaskDocument $document)
    {
        $this->authorizeLog($log);
        abort_unless($document->documentable_type === BuhTaskLog::class
            && (int) $document->documentable_id === (int) $log->id, 404);

        if ($this->documentsLocked($log)) {
            return response()->json([
                'success' => false,
                'message' => 'Нельзя удалить документ у закрытой задачи или задачи на проверке',
            ], 422);
        }

        Storage::disk('local')->delete($document->path);
        $document->delete();

        return response()->json(['success' => true, 'log' => $this->formatLog($log)]);
    }

    // =============================================
    // ВНЕПЛАНОВЫЕ ЗАДАЧИ (BuhAdhocTask)
    // =============================================

    /**
     * Одна задача одному сотруднику. Форма страницы шлёт пачку (storeAdhocBatch), этот
     * адрес остался для прежних вызовов и отвечает в прежнем виде. Правила те же: компания
     * должна быть закреплена за исполнителем.
     */
    public function storeAdhoc(Request $request)
    {
        $validated = $request->validate($this->adhocRules() + [
            'employee_id' => 'required|integer',
            'client_id'   => 'nullable|integer',
        ], $this->adhocMessages());

        $author = auth('employee')->user();
        [[$assignee, $clients]] = AdhocAssignments::resolve($author, [[
            'employee_id' => (int) $validated['employee_id'],
            'client_ids'  => !empty($validated['client_id']) ? [(int) $validated['client_id']] : [],
        ]]);

        $adhoc = $this->createAdhocTasks($author, $validated, [[$assignee, $clients]], $request->file('file'))[0];

        return response()->json([
            'success' => true,
            // Добавлять в текущий список — только если назначено себе
            'mine'    => $assignee->id === $author->id,
            'assignee_name' => $assignee->full_name,
            // Поручение другому сотруднику — строка для вкладки «Я поручил»: она появляется
            // там сразу, иначе задача пропадала бы с экрана до перезагрузки страницы.
            'assigned' => $assignee->id === $author->id
                ? null
                : $this->assignedRow($adhoc->load('client:id,name', 'employee:id,full_name'), CarbonImmutable::now()->toDateString()),
            // Строка для списка на экране — общая с задачами, рождёнными по событию.
            'task' => $this->adhocTaskRow($adhoc),
        ]);
    }

    /**
     * Пачка задач из формы «Добавить задачу»: несколько сотрудников, у каждого свои
     * компании. Каждая пара «сотрудник + компания» — отдельная задача, как если бы её
     * завели руками; сотрудник без компаний получает одну задачу без компании.
     */
    public function storeAdhocBatch(Request $request)
    {
        $validated = $request->validate($this->adhocRules() + [
            'assignments'               => 'required|array|min:1',
            'assignments.*.employee_id' => 'required|integer|distinct',
            'assignments.*.client_ids'  => 'array',
            'assignments.*.client_ids.*' => 'integer',
        ], $this->adhocMessages() + [
            'assignments.required' => 'Выберите сотрудника',
        ]);

        $author = auth('employee')->user();
        $batch  = AdhocAssignments::resolve($author, array_map(fn (array $a) => [
            'employee_id' => (int) $a['employee_id'],
            'client_ids'  => array_map('intval', $a['client_ids'] ?? []),
        ], $validated['assignments']));

        $tasks = $this->createAdhocTasks($author, $validated, $batch, $request->file('file'));
        $today = CarbonImmutable::now()->toDateString();

        return response()->json([
            'success' => true,
            'created' => $tasks->count(),
            // Свои задачи — в список на экране, поручения — во вкладку «Я поручил».
            'tasks'    => $tasks->filter(fn ($t) => $t->employee_id === $author->id)
                ->map(fn ($t) => $this->adhocTaskRow($t))->values(),
            'assigned' => $tasks->reject(fn ($t) => $t->employee_id === $author->id)
                ->map(fn ($t) => $this->assignedRow($t->load('client:id,name', 'employee:id,full_name'), $today))->values(),
        ]);
    }

    /** Поля самой задачи — общие для одной задачи и для пачки. */
    private function adhocRules(): array
    {
        // Произвольная задача: не в смете, без стоимости, с датой-напоминанием,
        // назначается любому активному сотруднику (по умолчанию — себе). Клиент необязателен.
        return [
            'service_id'      => 'nullable|exists:services,id', // выбор из каталога
            'name'            => 'required|string|max:255',
            'description'     => 'nullable|string|max:2000',
            'clarification'   => 'nullable|string|max:2000', // что автор дописал к описанию из каталога
            'requires_review' => 'boolean',
            // Без поля — как в каталоге (у своей задачи — нет): так задача из каталога не
            // теряет правило БП, даже если её прислали в обход формы.
            'requires_document' => 'boolean',
            'due_date'        => 'required|date',
            'file'            => $this->documentFileRules(required: false), // необязательный документ
        ];
    }

    private function adhocMessages(): array
    {
        return [
            'employee_id.required' => 'Выберите сотрудника',
            'name.required'        => 'Введите название задачи',
            'due_date.required'    => 'Укажите дату',
            'file.max'             => 'Файл не должен превышать 40 МБ',
        ];
    }

    /**
     * Создать задачи по разобранной пачке ([[Employee, [Client|null, ...]], ...]) одной
     * транзакцией: или все, или ни одной. Файл, если он есть, кладётся в каждую задачу
     * своей копией — задачи живут отдельно, и удаление файла в одной не задевает другие.
     *
     * @return Collection<int, BuhAdhocTask>
     */
    private function createAdhocTasks(Employee $author, array $validated, array $batch, ?UploadedFile $file): Collection
    {
        $due = CarbonImmutable::parse($validated['due_date']);

        // Из каталога забираем название, описание и подпункты — СНИМКОМ, а не ссылкой:
        // правка услуги задним числом не должна менять уже созданные и закрытые задачи.
        // Описание в форме при этом закрыто для правки, поэтому присланное игнорируем;
        // своё автор пишет отдельным полем «Уточнение».
        $name        = $validated['name'];
        $description = $validated['description'] ?? null;
        $checklist   = null;
        $needsDoc    = (bool) ($validated['requires_document'] ?? false);

        if (!empty($validated['service_id'])) {
            $service = Service::with('children:id,parent_id,name,sort_order')->find($validated['service_id']);

            if ($service) {
                $name        = $service->name;
                $description = $service->description;
                // Тумблер в форме выставлен по каталогу, но автор вправе его переключить.
                $needsDoc    = (bool) ($validated['requires_document'] ?? $service->requires_document);
                $items       = $service->children
                    ->sortBy('sort_order')
                    ->map(fn ($child) => ['name' => $child->name, 'done' => false])
                    ->values();

                $checklist = $items->isNotEmpty() ? $items->all() : null;
            }
        }

        $stored = [];

        try {
            return DB::transaction(function () use ($author, $validated, $batch, $file, $due, $name, $description, $checklist, $needsDoc, &$stored) {
                $tasks = collect();

                foreach ($batch as [$assignee, $clients]) {
                    foreach ($clients as $client) {
                        $adhoc = BuhAdhocTask::create([
                            'employee_id'     => $assignee->id,
                            'created_by'      => $author->id, // поручение: попадёт во вкладку «Я поручил», ему же на проверку
                            // Задачу себе сотрудник и так только что видел — уведомляем лишь того, кому поручили
                            'assign_seen_at'  => $assignee->id === $author->id ? now() : null,
                            'rework_seen_at'  => now(),
                            'client_id'       => $client?->id,
                            'service_id'      => $validated['service_id'] ?? null,
                            'name'            => $name,
                            'description'     => $description,
                            'clarification'   => $validated['clarification'] ?? null,
                            'checklist'       => $checklist,
                            // Поручение сотрудник не закрывает сам: выполнил — сдал, принимает автор.
                            // Тумблер «на проверку» остаётся только у задач, заведённых себе.
                            'requires_review' => $assignee->id !== $author->id
                                ? true
                                : (bool) ($validated['requires_review'] ?? false),
                            'requires_document' => $needsDoc,
                            'cost'            => 0,
                            'year'            => $due->year,
                            'month'           => $due->month,
                            'due_day'         => $due->day,
                            'status'          => 'pending',
                            'paused_seconds'  => 0,
                        ]);

                        // Необязательный документ — прикрепляем сразу при создании (автор может
                        // приложить даже когда задача назначена другому сотруднику).
                        if ($file) {
                            $originalName = $file->getClientOriginalName();
                            $safeName     = pathinfo($originalName, PATHINFO_FILENAME) . '_' . time() . '.' . $file->getClientOriginalExtension();
                            $stored[]     = $path = $file->storeAs('buh_adhoc_documents/' . $adhoc->id, $safeName, 'local');
                            // Файл автора — материал к задаче, а не её результат.
                            $adhoc->documents()->create(['path' => $path, 'name' => $originalName, 'from_author' => true]);
                        }

                        $tasks->push($adhoc);
                    }
                }

                return $tasks;
            });
        } catch (\Throwable $e) {
            // Задачи откатились вместе с транзакцией, а файлы на диске остались бы сиротами.
            Storage::disk('local')->delete(array_filter($stored));

            throw $e;
        }
    }

    public function startAdhoc(BuhAdhocTask $task)
    {
        $this->authorizeAdhoc($task);

        return $this->startClock($task);
    }

    public function pauseAdhoc(BuhAdhocTask $task)
    {
        $this->authorizeAdhoc($task);

        if ($task->status !== 'running') {
            return response()->json(['success' => false, 'message' => 'Задача не запущена'], 422);
        }

        $task->bankWorkedTime(now());
        $task->status = 'paused';
        $task->save();

        return response()->json(['success' => true, 'log' => $this->formatAdhoc($task)]);
    }

    public function completeAdhoc(BuhAdhocTask $task)
    {
        $this->authorizeAdhoc($task);

        $now = now();

        $task->bankWorkedTime($now);

        // Задачу с подпунктами нельзя закрыть, пока все не отмечены — как у плановых.
        // Обхода (принудительного закрытия) у внеплановых нет: их никто не обязан
        // сдавать в срок, поэтому и повода закрывать «как есть» не возникает.
        if ($task->hasUncheckedItems()) {
            return response()->json([
                'success'            => false,
                'requires_checklist' => true,
                'message'            => 'Отметьте все подпункты, прежде чем завершить задачу',
            ], 422);
        }

        // Как у БП «С документом». Обхода у исполнителя нет: снять требование может
        // только автор (waiveDocumentAdhoc).
        if ($task->missesRequiredDocument()) {
            return response()->json([
                'success'           => false,
                'requires_document' => true,
                'message'           => 'Для завершения задачи нужно прикрепить документ',
            ], 422);
        }

        // Задача с проверкой уходит на ревью (3-дневный срок), НО если принимать её некому
        // (сам главбух клиента её и выполнил, клиент не указан) — закрываем сразу.
        //
        // Поручение уходит на приёмку всегда, даже без галочки: «выполнено» от исполнителя
        // означает «сдал», а закрывает задачу тот, кто поручил. Проверяем это здесь, а не
        // только при создании, чтобы правило действовало и на поручения, заведённые раньше.
        $needsReview = ($task->requires_review || $task->isAssignment())
            && $this->reviewerForAdhoc($task) !== null;

        if ($needsReview) {
            $task->status            = 'review';
            $task->review_comment    = null;
            $task->review_started_at = $now;
        } else {
            $task->status       = 'completed';
            $task->completed_at = $now;
        }
        $task->save();

        return response()->json(
            ['success' => true, 'log' => $this->formatAdhoc($task)]
            + $this->spawnedPayload($this->fireEventTrigger($task))
        );
    }

    // =============================================
    // ПРОВЕРКА ГЛАВБУХОМ (шаг 7.2): принять / вернуть задачу бухгалтера
    // =============================================

    /** Действие проверки доступно admin или главбуху этого клиента (responsible_employee_id). */
    private function authorizeReview(int $clientId): void
    {
        $me = auth('employee')->user();
        abort_unless(
            $me->isAdmin() || Client::whereKey($clientId)->where('responsible_employee_id', $me->id)->exists(),
            403,
            'Нет прав на проверку этой задачи'
        );
    }

    /**
     * Кому уходит внеплановая задача на проверку.
     *
     * Поручение принимает тот, кто поручил: попросил — сам и прими. Если автор
     * неизвестен (задачи до появления поля), уже не работает или завёл задачу себе —
     * возвращаемся к прежнему адресату, главбуху клиента.
     *
     * NULL означает «принимать некому» — тогда галочка «с проверкой» ни к чему не ведёт
     * и задача закрывается сразу. Так бывает, когда её выполнил сам главбух клиента или
     * когда клиент вообще не указан (раньше такая задача зависала в статусе review
     * без единого сотрудника, который мог бы её принять).
     */
    private function reviewerForAdhoc(BuhAdhocTask $task): ?int
    {
        if ($task->isAssignment()) {
            $author = $task->creator;
            if ($author && $author->status === 'active') {
                return (int) $author->id;
            }
        }

        if (!$task->client_id) {
            return null;
        }

        $responsible = (int) ($task->client?->responsible_employee_id ?? 0);

        return $responsible && $responsible !== (int) $task->employee_id ? $responsible : null;
    }

    /**
     * Принять/вернуть внеплановую задачу может её проверяющий (см. reviewerForAdhoc) или admin.
     *
     * Отдельный случай — задача уже висит на проверке, а адресата у неё нет: так бывает,
     * когда её выполнил сам главбух клиента (по нынешним правилам она бы закрылась сразу,
     * но записи от прежних правил остались). Разгрести такую даём главбуху клиента —
     * иначе она застрянет в review навсегда.
     */
    private function authorizeReviewAdhoc(BuhAdhocTask $task): void
    {
        $me       = auth('employee')->user();
        $reviewer = $this->reviewerForAdhoc($task);

        if ($me->isAdmin() || $reviewer === (int) $me->id) {
            return;
        }

        abort_unless(
            $reviewer === null && $task->client_id
                && Client::whereKey($task->client_id)->where('responsible_employee_id', $me->id)->exists(),
            403,
            'Нет прав на проверку этой задачи'
        );
    }

    public function approveReview(BuhTaskLog $log)
    {
        abort_if($log->status !== 'review', 422, 'Задача не на проверке');
        $this->authorizeReview((int) $log->client_id);

        $log->update([
            'status'       => 'completed',
            'completed_at' => now(),
            'reviewed_at'  => now(),
            'reviewed_by'  => auth('employee')->id(),
        ]);

        // Дочернюю по событию получает исполнитель, а не принявший главбух.
        return response()->json(['success' => true] + $this->spawnedPayload($this->fireEventTrigger($log)));
    }

    public function rejectReview(Request $request, BuhTaskLog $log)
    {
        abort_if($log->status !== 'review', 422, 'Задача не на проверке');
        $this->authorizeReview((int) $log->client_id);

        $validated = $request->validate(
            ['comment' => ['required', 'string', 'max:2000']],
            ['comment.required' => 'Укажите, что нужно исправить']
        );

        $log->update([
            'status'         => 'rework',
            'review_comment' => $validated['comment'],
            'rework_count'   => $log->rework_count + 1,
            'reviewed_at'    => now(),
            'reviewed_by'    => auth('employee')->id(),
            'rework_seen_at' => null, // новый возврат — уведомление исполнителю всплывает снова
        ]);

        return response()->json(['success' => true]);
    }

    public function approveReviewAdhoc(BuhAdhocTask $task)
    {
        abort_if($task->status !== 'review', 422, 'Задача не на проверке');
        $this->authorizeReviewAdhoc($task);

        $task->update([
            'status'       => 'completed',
            'completed_at' => now(),
            'reviewed_at'  => now(),
            'reviewed_by'  => auth('employee')->id(),
        ]);

        // Дочернюю по событию получает исполнитель, а не принявший главбух.
        return response()->json(['success' => true] + $this->spawnedPayload($this->fireEventTrigger($task)));
    }

    public function rejectReviewAdhoc(Request $request, BuhAdhocTask $task)
    {
        abort_if($task->status !== 'review', 422, 'Задача не на проверке');
        $this->authorizeReviewAdhoc($task);

        $validated = $request->validate(
            ['comment' => ['required', 'string', 'max:2000']],
            ['comment.required' => 'Укажите, что нужно исправить']
        );

        $task->update([
            'status'         => 'rework',
            'review_comment' => $validated['comment'],
            'rework_count'   => $task->rework_count + 1,
            'reviewed_at'    => now(),
            'reviewed_by'    => auth('employee')->id(),
            'rework_seen_at' => null, // новый возврат — уведомление исполнителю всплывает снова
        ]);

        return response()->json(['success' => true]);
    }

    /**
     * Отметка подпункта внеплановой задачи. Пункты — снимок в самой задаче, поэтому
     * адресуемся позицией в списке: он после создания не меняется.
     */
    public function toggleChecklistAdhoc(Request $request, BuhAdhocTask $task)
    {
        $this->authorizeAdhoc($task);

        $checklist = $task->checklist ?? [];

        $validated = $request->validate([
            'index' => ['required', 'integer', 'min:0', 'max:' . max(0, count($checklist) - 1)],
            'done'  => ['required', 'boolean'],
        ]);

        // Закрытую задачу и ушедшую на проверку не перекраиваем: галочки уже приняты в работу.
        if (in_array($task->status, ['completed', 'review'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Нельзя менять подпункты у закрытой задачи или задачи на проверке',
            ], 422);
        }

        $checklist[$validated['index']]['done'] = $validated['done'];
        $task->checklist = $checklist;
        $task->save();

        return response()->json([
            'success'  => true,
            'children' => $task->checklistForView(),
        ]);
    }

    public function updateCommentAdhoc(Request $request, BuhAdhocTask $task)
    {
        $this->authorizeAdhoc($task);

        $validated = $request->validate([
            'employee_comment' => ['nullable', 'string', 'max:5000'],
        ]);

        $task->employee_comment = $validated['employee_comment'] ?: null;
        $task->save();

        return response()->json(['success' => true, 'log' => $this->formatAdhoc($task)]);
    }

    public function uploadDocumentAdhoc(Request $request, BuhAdhocTask $task)
    {
        $this->authorizeAdhoc($task);

        $request->validate([
            'file' => $this->documentFileRules(),
        ], [
            'file.required' => 'Выберите файл',
            'file.file'     => 'Не удалось прочитать файл — возможно, он превышает лимит сервера',
            'file.max'      => 'Файл не должен превышать 40 МБ',
        ]);

        if ($this->documentsLocked($task)) {
            return response()->json([
                'success' => false,
                'message' => 'Нельзя менять документы у закрытой задачи или задачи на проверке',
            ], 422);
        }

        if ($task->documents()->count() >= self::MAX_DOCUMENTS) {
            return response()->json([
                'success' => false,
                'message' => 'Не больше ' . self::MAX_DOCUMENTS . ' документов на задачу',
            ], 422);
        }

        $file         = $request->file('file');
        $originalName = $file->getClientOriginalName();
        $extension    = $file->getClientOriginalExtension();
        $safeName     = pathinfo($originalName, PATHINFO_FILENAME) . '_' . time() . '.' . $extension;
        $path         = $file->storeAs('buh_adhoc_documents/' . $task->id, $safeName, 'local');

        $task->documents()->create(['path' => $path, 'name' => $originalName]);

        return response()->json(['success' => true, 'log' => $this->formatAdhoc($task)]);
    }

    /** Удаление документа внеплановой задачи — пока не закрыта и не на проверке. */
    public function deleteDocumentAdhoc(BuhAdhocTask $task, BuhTaskDocument $document)
    {
        $this->authorizeAdhoc($task);
        abort_unless($document->documentable_type === BuhAdhocTask::class
            && (int) $document->documentable_id === (int) $task->id, 404);

        if ($this->documentsLocked($task)) {
            return response()->json([
                'success' => false,
                'message' => 'Нельзя удалить документ у закрытой задачи или задачи на проверке',
            ], 422);
        }

        Storage::disk('local')->delete($document->path);
        $document->delete();

        return response()->json(['success' => true, 'log' => $this->formatAdhoc($task)]);
    }

    /**
     * «Документ не нужен»: автор снимает требование документа со своей задачи. Иначе
     * начатое поручение, по которому файла не будет, нельзя ни закрыть, ни отозвать.
     * Только автор и только у незакрытой: у закрытой требование уже ничего не решает.
     */
    public function waiveDocumentAdhoc(BuhAdhocTask $task)
    {
        $me = auth('employee')->user();

        abort_unless((int) $task->created_by === (int) $me->id, 403);

        if (in_array($task->status, ['completed', 'review'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Задача уже сдана, требование документа снимать поздно',
            ], 422);
        }

        $task->update(['requires_document' => false]);

        return response()->json(['success' => true]);
    }

    public function resetAdhoc(BuhAdhocTask $task)
    {
        $this->authorizeAdhoc($task);

        $task->status            = 'pending';
        $task->started_at        = null;
        $task->resumed_at        = null;
        $task->paused_seconds    = 0;
        $task->completed_at      = null;
        $task->review_comment    = null;
        $task->review_started_at = null;
        $task->reviewed_at       = null;
        $task->reviewed_by       = null;
        $task->save();

        return response()->json(['success' => true, 'log' => $this->formatAdhoc($task)]);
    }

    /**
     * Удаление произвольной (внеплановой) задачи. Плановые задачи из сметы удалять
     * нельзя — они генерируются расписанием; удаляем только BuhAdhocTask, созданную
     * вручную. Доступно исполнителю задачи (тому, в чьём списке она висит).
     *
     * Поручивший тоже может убрать задачу — но лишь пока к ней не приступили: после
     * «Начать» удаление стёрло бы чужую работу вместе с таймером и документами.
     */
    public function destroyAdhoc(BuhAdhocTask $task)
    {
        $me = auth('employee')->user();

        if ((int) $task->created_by === (int) $me->id && $task->isAssignment()) {
            abort_unless($task->status === 'pending', 422, 'Задачу уже взяли в работу — отозвать нельзя');
        } else {
            $this->authorizeAdhoc($task);
        }

        // Файлы: и новые (documents), и оставшийся от старой схемы одиночный
        foreach ($task->documents as $doc) {
            Storage::disk('local')->delete($doc->path);
        }
        $task->documents()->delete();
        if ($task->document_path) {
            Storage::disk('local')->delete($task->document_path);
        }

        $task->delete();

        return response()->json(['success' => true]);
    }

    // =============================================
    // ПРИВАТНЫЕ МЕТОДЫ
    // =============================================

    /**
     * Запуск таймера плановой или внеплановой задачи.
     *
     * У сотрудника идёт только один таймер. Запуск новой задачи ставит на паузу всё, что
     * у него уже идёт, плановое и внеплановое вместе, с честно досчитанным временем.
     * Ответ несёт и эти задачи (paused), чтобы экран показал паузу без перезагрузки.
     *
     * Подпункт исключение: галочка шлёт старт и сразу завершение, задача «идёт» долю
     * секунды. Его старт не трогает задачу, над которой человек сейчас работает.
     */
    private function startClock(BuhTaskLog|BuhAdhocTask $task): JsonResponse
    {
        $exclusive = !($task instanceof BuhTaskLog && $task->estimateItem?->parent_id);

        $paused = DB::transaction(function () use ($task, $exclusive) {
            // Строка сотрудника под замком: два старта разом (двойной клик, две вкладки)
            // идут по очереди, и второй уже видит, что запустил первый.
            $task::lockClockOwner($task->employee_id);
            $task->refresh();

            $now = now();

            if ($task->status === 'pending') {
                $task->status     = 'running';
                $task->started_at = $now;
                $task->resumed_at = $now;
            } elseif (in_array($task->status, ['paused', 'rework'], true)) {
                $task->status     = 'running';
                $task->resumed_at = $now;
            }

            $task->save();

            return $exclusive && $task->status === 'running'
                ? $this->pauseOtherClocks($task, $now)
                : [];
        });

        return response()->json([
            'success' => true,
            'log'     => $task instanceof BuhTaskLog ? $this->formatLog($task) : $this->formatAdhoc($task),
            'paused'  => $paused,
        ]);
    }

    /** Ставит на паузу все прочие идущие задачи исполнителя $current. Вызывать под замком сотрудника. */
    private function pauseOtherClocks(BuhTaskLog|BuhAdhocTask $current, \DateTimeInterface $now): array
    {
        $running = fn (string $model) => $model::where('employee_id', $current->employee_id)
            ->where('status', 'running')
            ->when($current instanceof $model, fn ($q) => $q->whereKeyNot($current->getKey()))
            ->get();

        $paused = [];

        foreach ($running(BuhTaskLog::class) as $log) {
            $log->pauseClockAt($now);
            $paused[] = ['type' => 'planned', 'log' => $this->formatLog($log)];
        }

        foreach ($running(BuhAdhocTask::class) as $task) {
            $task->pauseClockAt($now);
            $paused[] = ['type' => 'adhoc', 'log' => $this->formatAdhoc($task)];
        }

        return $paused;
    }

    private function authorizeLog(BuhTaskLog $log): void
    {
        $employee = auth('employee')->user();
        abort_if($log->employee_id !== $employee->id, 403);
    }

    /**
     * Лог слота глазами конкретного исполнителя. Закрытая задача (и ушедшая на проверку) —
     * ОБЩИЙ факт: её видит любой, кто окажется исполнителем этого БП, поэтому после смены
     * исполнителя прошлые закрытые периоды не всплывают у нового бухгалтера как «просрочено».
     * А незаконченная работа личная: чужой лог «в работе» не подхватываем — иначе сотрудник
     * увидел бы чужой таймер и упёрся в 403 при попытке что-то с ним сделать.
     */
    private function logForEmployee(?Collection $slot, ?int $employeeId): ?BuhTaskLog
    {
        if (!$slot || $slot->isEmpty()) {
            return null;
        }

        $finished = $slot->whereIn('status', ['completed', 'review']);
        if ($finished->isNotEmpty()) {
            return $this->pickLog($finished);
        }

        return $employeeId ? $slot->firstWhere('employee_id', $employeeId) : null;
    }

    /**
     * Победитель среди логов одного слота: после переназначения БП у периода могут
     * оказаться записи разных исполнителей. Берём самый «продвинутый» статус, при
     * равенстве — закрытую раньше (настоящая работа, а не повторное закрытие фантома).
     */
    private function pickLog(Collection $slot): ?BuhTaskLog
    {
        // Правило общее с обходом задач страницы руководителя и «Микромира» (SlotLog)
        return $slot->reduce(fn (?BuhTaskLog $best, BuhTaskLog $log) => $best === null || SlotLog::better($log, $best) ? $log : $best);
    }

    private function authorizeAdhoc(BuhAdhocTask $task): void
    {
        $employee = auth('employee')->user();
        abort_if($task->employee_id !== $employee->id, 403);
    }

    /**
     * Уходит ли задача на проверку вместо закрытия.
     *
     * Проверяет главбух клиента (responsible_employee_id), поэтому свою же работу он
     * не проверяет: такая задача закрывается сразу.
     *
     * Подпункт на проверку не ходит вовсе: он не самостоятельная задача, а галочка
     * внутри своей. Иначе отмеченный подпункт зависал бы в review и родителя было бы
     * не закрыть — закрытие считает выполненными только подпункты со статусом completed.
     */
    private function needsReview(BuhTaskLog $log): bool
    {
        if ($log->estimateItem?->parent_id !== null) {
            return false;
        }

        $responsibleId = Client::whereKey($log->client_id)->value('responsible_employee_id');

        return (bool) $log->estimateItem?->service?->requires_review
            && (int) $log->employee_id !== (int) $responsibleId;
    }

    /** Документы задачи для фронта: [{id, name, url}], по порядку добавления. */
    private function docs($model): array
    {
        return $model->documents
            ->map(fn ($d) => ['id' => $d->id, 'name' => $d->name, 'url' => $d->url, 'from_author' => (bool) $d->from_author])
            ->values()
            ->all();
    }

    /**
     * Запустить триггер «по событию» после закрытия задачи.
     *
     * Задача с обязательной проверкой уходит не в completed, а в review — тогда
     * тут ничего не происходит, и триггер сработает позже, на приёмке главбухом.
     * Сам EventTriggeredTasks гасит любые свои ошибки: закрытие задачи из-за него
     * упасть не может.
     *
     * Принудительно закрытая задача дочернюю не рождает — это решает сам
     * EventTriggeredTasks по отметке force_closed, в том числе когда сюда пришли
     * из приёмки главбухом.
     */
    private function fireEventTrigger(BuhTaskLog|BuhAdhocTask $task): ?BuhAdhocTask
    {
        return $task->status === 'completed'
            ? EventTriggeredTasks::afterCompleted($task)
            : null;
    }

    /**
     * Прибавка к ответу: родившаяся по событию дочерняя задача.
     *
     * Готовую строку кладём, только если задача досталась тому, кто сейчас на
     * экране, — тогда она появляется в списке без перезагрузки. При приёмке
     * главбухом дочернюю получает исполнитель, поэтому строки нет, остаётся
     * только название для сообщения.
     */
    private function spawnedPayload(?BuhAdhocTask $spawned): array
    {
        if (!$spawned) {
            return [];
        }

        return [
            'spawned' => (int) $spawned->employee_id === (int) auth('employee')->id()
                ? $this->adhocTaskRow($spawned)
                : null,
            'spawned_name' => $spawned->name,
        ];
    }

    /**
     * Строка внеплановой задачи для списка в БухЗадачнике — в той же форме, в какой
     * её отдаёт index(). Одна на всех, кто добавляет задачу на экран без перезагрузки:
     * только что созданную и родившуюся по событию.
     */
    private function adhocTaskRow(BuhAdhocTask $adhoc): array
    {
        $adhoc->loadMissing('client:id,name', 'creator:id,full_name', 'documents');

        $due = $adhoc->due_day
            ? CarbonImmutable::create(
                $adhoc->year,
                $adhoc->month,
                min((int) $adhoc->due_day, CarbonImmutable::create($adhoc->year, $adhoc->month, 1)->daysInMonth)
            )
            : null;

        return [
            'uid'              => 'adhoc_' . $adhoc->id,
            'type'             => 'adhoc',
            'is_custom'        => true,
            'adhoc_id'         => $adhoc->id,
            'assigned_by_name' => $adhoc->isAssignment() ? $adhoc->creator?->full_name : null,
            'client_id'        => $adhoc->client_id,
            'client_name'      => $adhoc->client?->name,
            'year'             => $adhoc->year,
            'month'            => $adhoc->month,
            'name'             => $adhoc->name,
            'service_group'    => null,
            'cost'             => (float) $adhoc->cost,
            'periodicity'      => null,
            'reporting_period' => null,
            'due_day'          => $adhoc->due_day,
            'due_date'         => $due?->toDateString(),
            'comment'          => null,
            'description'      => $adhoc->description,
            'clarification'    => $adhoc->clarification,
            'requires_review'  => $adhoc->requires_review,
            'status'           => $adhoc->status,
            'elapsed_seconds'  => $this->calcElapsed($adhoc),
            'review_comment'   => $adhoc->review_comment,
            'employee_comment' => $adhoc->employee_comment,
            'quantity'         => 1,
            'allows_quantity'  => false,
            'actual_quantity'  => null,
            'requires_document' => (bool) $adhoc->requires_document,
            // Снять требование может только автор — у задачи себе это сам исполнитель.
            'can_waive_document' => (int) $adhoc->created_by === (int) auth('employee')->id(),
            'documents'        => $this->docs($adhoc),
            'from_event'       => $adhoc->isTriggered(),
            'from_event_name'  => $adhoc->trigger_source_name,
            'children'         => $adhoc->checklistForView(),
            'loading'          => false,
            'client_resumed_at' => null,
        ];
    }

    private function formatLog(BuhTaskLog $log): array
    {
        return [
            'id'              => $log->id,
            'status'          => $log->status,
            'elapsed_seconds' => $this->calcElapsed($log),
            'review_comment'  => $log->review_comment,
            'employee_comment' => $log->employee_comment,
            'actual_quantity' => $log->actual_quantity,
            'documents'       => $this->docs($log->load('documents')),
            'force_closed'        => (bool) $log->force_closed,
            'force_close_comment' => $log->forceCloseNote(),
        ];
    }

    /** Строка вкладки «Я поручил». Одна форма для первой отрисовки и для только что созданной задачи. */
    private function assignedRow(BuhAdhocTask $a, string $todayStr): array
    {
        $dueDate = $a->due_day
            ? CarbonImmutable::create($a->year, $a->month, min((int) $a->due_day, CarbonImmutable::create($a->year, $a->month, 1)->daysInMonth))->toDateString()
            : null;

        return [
            'adhoc_id'         => $a->id,
            'name'             => $a->name,
            'client_name'      => $a->client?->name,
            'doer_name'        => $a->employee?->full_name,
            'due_date'         => $dueDate,
            'status'           => $a->status,
            'requires_review'  => (bool) $a->requires_review,
            'requires_document' => (bool) $a->requires_document,
            'employee_comment' => $a->employee_comment,
            'review_comment'   => $a->review_comment,
            'completed_at'     => $a->completed_at?->toDateString(),
            // Просрочка — только у незакрытых: у выполненной задержка уже неважна.
            'is_overdue'       => $dueDate !== null && $dueDate < $todayStr
                && !in_array($a->status, ['completed', 'review'], true),
        ];
    }

    private function formatAdhoc(BuhAdhocTask $task): array
    {
        return [
            'id'              => $task->id,
            'status'          => $task->status,
            'elapsed_seconds' => $this->calcElapsed($task),
            'review_comment'  => $task->review_comment,
            'employee_comment' => $task->employee_comment,
            'documents'       => $this->docs($task->load('documents')),
        ];
    }

    /**
     * Строка вкладки «Выполненные» для плановой задачи. Общая для выполненных и переданных.
     */
    private function completedPlannedRow(BuhTaskLog $l, Collection $logs, CarbonImmutable $today): array
    {
        $item    = $l->estimateItem;
        $service = $item?->service;

        return [
            'id'           => 'log_' . $l->id,
            'type'         => 'planned',
            'name'         => $item?->name ?? '—',
            'branch_label' => $item?->branch_label,
            'client_id'    => $l->client_id, // фильтр вкладки «Выполненные»
            'client_name'  => $l->client?->name ?? '—',
            'completed_at' => $l->completed_at?->toIso8601String(),
            'employee_comment' => $l->employee_comment,
            'comment_url'      => route('buhtasks.logs.comment', $l->id),
            'elapsed_seconds'   => $this->calcElapsed($l),
            'description'       => $service?->description,
            'comment'          => $service?->comment,
            'periodicity'      => $item?->periodicity,
            'reporting_period' => $this->reportingPeriodForLog($l, $item, $today->year),
            'due_date'         => $l->due_date?->toDateString(),
            'allows_quantity'  => (bool) ($service?->allows_quantity),
            'quantity'         => (int) ($item?->quantity ?? 0),
            'actual_quantity'  => $l->actual_quantity,
            'requires_document' => (bool) ($service?->requires_document),
            // Эталонный БП: к его задачам принимаем только машиночитаемые форматы,
            // и выбор файла сразу сужаем — иначе человек узнает об отказе после загрузки.
            'autoaudit' => (bool) ($service?->reference_id),
            'documents'        => $this->docs($l),
            'force_closed'        => (bool) $l->force_closed,
            'force_close_comment' => $l->forceCloseNote(),
            'children'         => ($item?->children ?? collect())->map(function ($child) use ($logs, $l) {
                $cSlotKey = $l->due_date ? '-' . $l->due_date->toDateString() : '';
                $childLog = $this->logForEmployee($logs->get($l->year . '-' . $l->month . '-' . $child->id . $cSlotKey), $l->employee_id);
                $cs = $child->service;

                return [
                    'id'                => $child->id,
                    'name'              => $child->name,
                    'status'            => $childLog?->status ?? 'pending',
                    'allows_quantity'   => (bool) ($cs?->allows_quantity),
                    'quantity'          => (int) $child->quantity,
                    'actual_quantity'   => $childLog?->actual_quantity,
                    'requires_document' => (bool) ($cs?->requires_document),
                    'documents'         => $childLog ? $this->docs($childLog) : [],
                ];
            })->values()->toArray(),
        ];
    }

    /**
     * «До вас»: кто уже работал над этой задачей и сколько, по записям «Передана» слота.
     *
     * @return array<int, array{name: string, seconds: int}>
     */
    private function handedBefore(?Collection $slot, Collection $employeeNames): array
    {
        return ($slot ?? collect())
            ->where('status', BuhTaskLog::STATUS_HANDED)
            ->map(fn ($l) => [
                'name'    => $employeeNames->get($l->employee_id) ?? 'Сотрудник',
                'seconds' => (int) $l->paused_seconds,
            ])
            ->values()
            ->all();
    }

    private function calcElapsed($log): int
    {
        if (!$log || !$log->started_at) return 0;

        $now = now()->timestamp;

        return match ($log->status) {
            'running'   => $log->paused_seconds + ($log->resumed_at ? max(0, $now - $log->resumed_at->timestamp) : 0),
            'paused', 'review', 'rework', 'completed', BuhTaskLog::STATUS_HANDED => $log->paused_seconds,
            default     => 0,
        };
    }
}
