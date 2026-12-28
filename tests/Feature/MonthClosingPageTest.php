<?php

namespace Tests\Feature;

use App\Models\Audit;
use App\Models\AuditTaskReview;
use App\Models\AutoAuditFinding;
use App\Models\AutoAuditFindingMessage;
use App\Models\AutoAuditResult;
use App\Models\BuhTaskLog;
use App\Models\Client;
use App\Models\ClientResponsibleChange;
use App\Models\Employee;
use App\Models\Estimate;
use App\Models\EstimateItem;
use App\Models\Module;
use App\Models\Periodicity;
use App\Models\Role;
use App\Models\Service;
use App\Models\Tenant;
use App\Services\AutoAudit\AutoAuditRunner;
use App\Services\MonthClosing\MonthClosingBoard;
use App\Support\TenantContext;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * «Закрытие месяца», первый шаг: кто видит страницу, когда месяц клиента закрыт, какой у
 * него срок, что держит его открытым и что число запросов не растёт с числом клиентов.
 *
 * Сегодня 10.11.2026. Работа за сентябрь в задачах октября, срок задач 5-го числа.
 */
class MonthClosingPageTest extends TestCase
{
    use DatabaseTransactions;

    private Tenant $tenant;
    private Employee $admin;
    private Service $bank;

    private static int $inn = 0;

    protected function connectionsToTransact(): array
    {
        return ['mysql'];
    }

    protected function setUpTraits()
    {
        config([
            'database.default' => 'mysql',
            'database.connections.mysql.database' => 'erp_fineco',
            'database.connections.mysql.url' => null,
        ]);
        DB::purge('mysql');

        return parent::setUpTraits();
    }

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-10 12:00:00');

        Periodicity::firstOrCreate(['name' => 'Ежемесячно'], ['kind' => 'monthly']);

        $this->tenant = Tenant::create([
            'name'   => 'Фирма закрытия ' . uniqid(),
            'slug'   => 'month-closing-' . uniqid(),
            'status' => Tenant::STATUS_ACTIVE,
        ]);
        TenantContext::set($this->tenant);

        $this->admin = $this->employee(Role::ADMIN);
        $this->bank  = $this->service('Банковские выписки');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // ── Доступ ────────────────────────────────────────────────────────────

    public function test_vendor_sees_the_page_always(): void
    {
        $this->asVendor()->get(route('month-closing.index'))
            ->assertOk()
            ->assertSee('Клиенты × месяцы')
            // Служебных пометок на странице нет: её читает руководитель.
            ->assertDontSee('Руководитель фирмы')
            ->assertDontSee('пока по последнему сроку')
            ->assertDontSee('Передачи клиентов');
    }

    public function test_manager_needs_the_flag(): void
    {
        $manager = fn () => $this->employee(Role::MANAGER, 'manager.' . $this->tenant->id)->fresh();

        $this->actingAs($manager(), 'employee')->get(route('month-closing.index'))->assertNotFound();
        $this->actingAs($manager(), 'employee')->get(route('clients.index'))->assertDontSee(route('month-closing.index'));

        $this->tenant->setMonthClosingEnabled(true);

        $this->actingAs($manager(), 'employee')->get(route('month-closing.index'))->assertOk();
        $this->actingAs($manager(), 'employee')->get(route('clients.index'))->assertSee(route('month-closing.index'));
    }

    public function test_accountant_and_admin_without_vendor_do_not_see_it(): void
    {
        $this->tenant->setMonthClosingEnabled(true);

        $this->actingAs($this->employee(Role::ACCOUNTANT), 'employee')->get(route('month-closing.index'))->assertNotFound();
        $this->actingAs($this->employee(Role::HEAD_ACCOUNTANT), 'employee')->get(route('month-closing.index'))->assertNotFound();
        $this->actingAs($this->admin, 'employee')->get(route('month-closing.index'))->assertNotFound();
    }

    public function test_card_of_another_firms_client_is_not_found(): void
    {
        $other   = Tenant::create(['name' => 'Чужая ' . uniqid(), 'slug' => 'other-' . uniqid(), 'status' => Tenant::STATUS_ACTIVE]);
        $foreign = TenantContext::for($other, fn () => Client::create(['name' => 'Чужой клиент', 'inn' => '02101202539999']));

        $this->asVendor()->get(route('month-closing.card', $foreign->id))->assertNotFound();
    }

    public function test_flag_command(): void
    {
        $this->artisan('month-closing:access', ['--tenant' => $this->tenant->id])
            ->expectsOutputToContain('«Закрытие месяца» руководителю закрыто')
            ->assertSuccessful();

        $this->artisan('month-closing:access', ['--tenant' => $this->tenant->id, '--on' => true])
            ->expectsOutputToContain('«Закрытие месяца» руководителю открыто')
            ->assertSuccessful();
        $this->assertTrue($this->tenant->fresh()->monthClosingEnabled());

        $this->artisan('month-closing:access', ['--tenant' => $this->tenant->id, '--on' => true, '--off' => true])->assertFailed();

        $this->artisan('month-closing:access', ['--tenant' => $this->tenant->id, '--off' => true])->assertSuccessful();
        $this->assertFalse($this->tenant->fresh()->monthClosingEnabled());
    }

    /** Главбуху страница открывается своим флагом и только вместе с руководителем. */
    public function test_head_accountant_needs_both_flags(): void
    {
        $chief = fn () => $this->employee(Role::HEAD_ACCOUNTANT, 'chief.' . $this->tenant->id)->fresh();
        // Меню смотрим на БухЗадачнике: главбуху нужен его модуль.
        $chief()->modules()->syncWithoutDetaching([Module::firstOrCreate(['name' => 'buhtasks'], ['display_name' => 'БухЗадачник'])->id]);

        $this->tenant->setMonthClosingChiefsEnabled(true);
        $this->actingAs($chief(), 'employee')->get(route('month-closing.index'))->assertNotFound();

        $this->tenant->setMonthClosingEnabled(true);
        $this->tenant->setMonthClosingChiefsEnabled(false);
        $this->actingAs($chief(), 'employee')->get(route('month-closing.index'))->assertNotFound();
        $this->actingAs($chief(), 'employee')->get(route('buhtasks.index'))->assertOk()->assertDontSee(route('month-closing.index'));

        $this->tenant->setMonthClosingChiefsEnabled(true);
        $this->actingAs($chief(), 'employee')->get(route('month-closing.index'))->assertOk();
        $this->actingAs($chief(), 'employee')->get(route('buhtasks.index'))->assertOk()->assertSee(route('month-closing.index'));

        // Бухгалтеру флаг главбухов ничего не даёт.
        $this->actingAs($this->employee(Role::ACCOUNTANT), 'employee')->get(route('month-closing.index'))->assertNotFound();
    }

    /** Главбух видит только своих клиентов и свою плитку: без фирмы, чипов и решений. */
    public function test_head_accountant_sees_only_own_clients(): void
    {
        $this->tenant->setMonthClosingEnabled(true);
        $this->tenant->setMonthClosingChiefsEnabled(true);

        $me    = $this->employee(Role::HEAD_ACCOUNTANT);
        $other = $this->employee(Role::HEAD_ACCOUNTANT);

        $mine = $this->client(['responsible_employee_id' => $me->id]);
        $this->task($mine, $this->item($mine, $this->bank), 10, 'completed');
        $theirs = $this->client(['responsible_employee_id' => $other->id]);
        $this->item($theirs, $this->bank);

        $check = fn ($response) => $response->assertOk()
            ->assertSee($mine->name)
            ->assertDontSee($theirs->name)
            ->assertDontSee('data-chips', false)
            ->assertDontSee('Ждут моего решения')
            ->assertViewHas('firm', null)
            ->assertViewHas('canDecide', false)
            ->assertViewHas('chiefs', fn ($chiefs) => $chiefs->pluck('id')->all() === [$me->id] && $chiefs->first()['pct'] === 100);

        $check($this->actingAs($me, 'employee')->get(route('month-closing.index', ['month' => '2026-09'])));
        // Чужой главбух в адресе ничего не меняет.
        $check($this->actingAs($me, 'employee')->get(route('month-closing.index', ['month' => '2026-09', 'chief' => $other->id])));

        $this->actingAs($me, 'employee')->get(route('month-closing.card', ['client' => $mine->id, 'month' => '2026-09']))->assertOk();
        $this->actingAs($me, 'employee')->get(route('month-closing.card', ['client' => $theirs->id, 'month' => '2026-09']))->assertNotFound();
    }

    /** Переданный клиент: прошлый месяц виден тому, кто его вёл, новый месяц новому главбуху. */
    public function test_head_accountant_sees_months_they_led(): void
    {
        $this->tenant->setMonthClosingEnabled(true);
        $this->tenant->setMonthClosingChiefsEnabled(true);

        $before = $this->employee(Role::HEAD_ACCOUNTANT);
        $after  = $this->employee(Role::HEAD_ACCOUNTANT);

        Carbon::setTestNow('2026-09-01 12:00:00');
        $client = $this->client(['responsible_employee_id' => $before->id]);
        $this->item($client, $this->bank);

        // Передали 20 октября: срок сентября прошёл, срок октября впереди.
        Carbon::setTestNow('2026-10-20 12:00:00');
        $client->update(['responsible_employee_id' => $after->id]);
        Carbon::setTestNow('2026-11-10 12:00:00');

        $this->assertSame($before->id, $this->cell($client, '2026-09')['chief']);
        $this->assertSame($after->id, $this->cell($client, '2026-10')['chief']);

        $this->actingAs($before, 'employee')->get(route('month-closing.index', ['month' => '2026-09']))->assertSee($client->name);
        $this->actingAs($before, 'employee')->get(route('month-closing.index', ['month' => '2026-10']))->assertDontSee($client->name);
        $this->actingAs($after, 'employee')->get(route('month-closing.index', ['month' => '2026-10']))->assertSee($client->name);
    }

    public function test_chiefs_flag_command(): void
    {
        $this->artisan('month-closing:access', ['--tenant' => $this->tenant->id, '--chiefs-on' => true])
            ->expectsOutputToContain('главбухам закрыто')
            ->expectsOutputToContain('только когда её откроют руководителю')
            ->assertSuccessful();

        $this->artisan('month-closing:access', ['--tenant' => $this->tenant->id, '--on' => true])
            ->expectsOutputToContain('главбухам открыто')
            ->assertSuccessful();
        $this->assertTrue($this->tenant->fresh()->monthClosingChiefsEnabled());

        $this->artisan('month-closing:access', ['--tenant' => $this->tenant->id, '--chiefs-on' => true, '--chiefs-off' => true])->assertFailed();

        $this->artisan('month-closing:access', ['--tenant' => $this->tenant->id, '--chiefs-off' => true])->assertSuccessful();
        $this->assertFalse($this->tenant->fresh()->monthClosingChiefsEnabled());
        $this->assertTrue($this->tenant->fresh()->monthClosingEnabled());
    }

    // ── Статусы ───────────────────────────────────────────────────────────

    /** Задача октября это работа за сентябрь: приняли её, и закрыт сентябрь, а не октябрь. */
    public function test_accepted_october_task_closes_september(): void
    {
        $client = $this->client();
        $item   = $this->item($client, $this->bank);
        $this->task($client, $item, 10, 'completed');

        $this->assertSame(MonthClosingBoard::CLOSED, $this->statusOf($client, '2026-09'));
        // Октябрь закрывают в ноябре, срок 05.11 прошёл.
        $this->assertSame(MonthClosingBoard::OVERDUE, $this->statusOf($client, '2026-10'));
    }

    public function test_task_on_review_does_not_close_the_month(): void
    {
        $client = $this->client();
        $this->task($client, $this->item($client, $this->bank), 10, 'review');

        $cell = $this->cell($client, '2026-09');

        $this->assertSame(MonthClosingBoard::OVERDUE, $cell['status']);
        $this->assertSame(['1 задача не закрыта'], $cell['reasons']);
    }

    public function test_month_before_its_deadline_is_open(): void
    {
        Carbon::setTestNow('2026-10-03 12:00:00');

        $client = $this->client();
        $this->item($client, $this->bank);

        $this->assertSame(MonthClosingBoard::OPEN, $this->statusOf($client, '2026-09'));
    }

    /** Срок закрытия = самый поздний срок задач месяца, а не срок первой задачи. */
    public function test_deadline_is_the_latest_task_due_date(): void
    {
        Carbon::setTestNow('2026-10-20 12:00:00');

        $client = $this->client();
        $this->item($client, $this->bank);
        $this->item($client, $this->service('Выгрузка базы 1С', 28));

        $cell = $this->cell($client, '2026-09');

        $this->assertSame('2026-10-28', $cell['deadline']->toDateString());
        // Банк просрочен с 05.10, но месяц ещё можно закрыть до 28.10.
        $this->assertSame(MonthClosingBoard::OPEN, $cell['status']);
        $this->assertSame(1, $cell['late']);
    }

    /** Ручной аудит в разработке и к закрытию не подключён: замечание месяц не держит. */
    public function test_manual_audit_remark_does_not_affect_closing_yet(): void
    {
        $client = $this->client();
        $log    = $this->task($client, $this->item($client, $this->bank), 10, 'completed');
        $this->remark($client, $log);

        $this->assertSame(MonthClosingBoard::CLOSED, $this->statusOf($client, '2026-09'));
    }

    /** Вопрос автоаудита держит месяц, только если страница автоаудита открыта руководителю. */
    public function test_auto_audit_question_blocks_only_when_auto_audit_is_open(): void
    {
        $osv    = $this->service('ОСВ', 5, AutoAuditRunner::REF_BALANCE_SHEET);
        $client = $this->client();
        $this->task($client, $this->item($client, $osv), 10, 'completed');
        AutoAuditResult::create([
            'client_id' => $client->id, 'rule' => '1', 'period_from' => '2026-09-01', 'period_to' => '2026-09-30',
            'outcome' => AutoAuditResult::MISMATCH, 'left_value' => 1000, 'right_value' => 500, 'difference' => 500, 'sources' => [],
        ]);

        $this->assertSame(MonthClosingBoard::CLOSED, $this->statusOf($client, '2026-09'));

        $this->tenant->setAutoAuditEnabled(true);

        $cell = $this->cell($client, '2026-09');
        $this->assertSame(MonthClosingBoard::OVERDUE, $cell['status']);
        $this->assertSame(['вопросы автоаудита'], $cell['reasons']);

        // Таблица считает вопросы облегчённо, без вкладки целиком: ответ тот же, что в карточке.
        $this->assertSame(MonthClosingBoard::OVERDUE, $this->tableStatusOf($client, '2026-09'));

        // Клиента без полного обслуживания автоаудит не проверяет: его строка не в счёт.
        $client->update(['serves_payroll' => false]);
        $this->assertSame(MonthClosingBoard::CLOSED, $this->statusOf($client, '2026-09'));
        $this->assertSame(MonthClosingBoard::CLOSED, $this->tableStatusOf($client, '2026-09'));
    }

    /**
     * Задачи приняты, бухгалтер ответил, ход руководителя: клетка «ждёт руководителя», и срок
     * тут не важен. Открытая задача возвращает обычный красный: сначала доделывает бухгалтер.
     */
    public function test_month_waiting_only_for_the_chief_is_violet(): void
    {
        $osv    = $this->service('ОСВ', 5, AutoAuditRunner::REF_BALANCE_SHEET);
        $client = $this->client();
        $this->task($client, $this->item($client, $osv), 10, 'completed');
        $this->answered($this->auditRow($client));
        $this->tenant->setAutoAuditEnabled(true);

        $cell = $this->cell($client, '2026-09');
        $this->assertSame(MonthClosingBoard::CHIEF, $cell['status']);
        $this->assertTrue($cell['chiefWaits']);
        $this->assertSame(['ответы ждут решения руководителя'], $cell['reasons']);
        $this->assertSame(MonthClosingBoard::CHIEF, $this->tableStatusOf($client, '2026-09'));

        $this->task($client, $this->item($client, $this->bank), 10, 'running');

        $this->assertSame(MonthClosingBoard::OVERDUE, $this->statusOf($client, '2026-09'));
        $this->assertSame(MonthClosingBoard::OVERDUE, $this->tableStatusOf($client, '2026-09'));
    }

    /** Вопрос к бухгалтеру важнее: пока он висит, месяц красный, даже если другой ответ ждёт руководителя. */
    public function test_question_to_the_accountant_keeps_the_month_red(): void
    {
        $osv    = $this->service('ОСВ', 5, AutoAuditRunner::REF_BALANCE_SHEET);
        $client = $this->client();
        $this->task($client, $this->item($client, $osv), 10, 'completed');
        $this->answered($this->auditRow($client, '1'));
        $this->auditRow($client, '4');
        $this->tenant->setAutoAuditEnabled(true);

        $this->assertSame(MonthClosingBoard::OVERDUE, $this->statusOf($client, '2026-09'));
        $this->assertSame(MonthClosingBoard::OVERDUE, $this->tableStatusOf($client, '2026-09'));
        // Но в фильтр «Ждут моего решения» клиент попадает: один ответ ждёт руководителя.
        $this->assertTrue($this->cell($client, '2026-09')['chiefWaits']);
    }

    /** Главбуху месяц, ждущий руководителя, засчитан как закрытый. Фирме нет: месяц не закрыт. */
    public function test_waiting_month_counts_as_closed_for_the_chief_not_for_the_firm(): void
    {
        $osv    = $this->service('ОСВ', 5, AutoAuditRunner::REF_BALANCE_SHEET);
        $client = $this->client();
        $this->task($client, $this->item($client, $osv), 10, 'completed');
        $this->answered($this->auditRow($client));
        $this->tenant->setAutoAuditEnabled(true);

        $this->asVendor()->get(route('month-closing.index', ['month' => '2026-09']))
            ->assertOk()
            ->assertViewHas('firm', fn (array $firm) => $firm['pct'] === 0 && $firm['chief'] === 1)
            ->assertViewHas('chiefs', fn ($chiefs) => $chiefs->first()['pct'] === 100 && $chiefs->first()['chief'] === 1)
            ->assertSee('ждёт руководителя');
    }

    /** «Ждут моего решения» оставляет клиентов, где ответ ждёт руководителя хоть в одном месяце. */
    public function test_wait_filter_keeps_clients_waiting_for_the_chief(): void
    {
        $osv     = $this->service('ОСВ', 5, AutoAuditRunner::REF_BALANCE_SHEET);
        $waiting = $this->client();
        $other   = $this->client();
        $this->task($waiting, $this->item($waiting, $osv), 10, 'completed');
        $this->task($other, $this->item($other, $osv), 10, 'completed');
        $this->answered($this->auditRow($waiting));
        $this->tenant->setAutoAuditEnabled(true);

        $ids = fn ($rows) => $rows->pluck('client.id')->sort()->values()->all();

        $this->asVendor()->get(route('month-closing.index', ['month' => '2026-09']))
            ->assertOk()
            ->assertViewHas('waitCount', 1)
            ->assertSee('Ждут моего решения · 1')
            // Окно просмотра файлов то же, что на «Все сверки».
            ->assertSee('function docViewerState()', false)
            ->assertSee('function sheetPreview()', false)
            ->assertViewHas('rows', fn ($rows) => $ids($rows) === collect([$waiting->id, $other->id])->sort()->values()->all());

        $this->asVendor()->get(route('month-closing.index', ['month' => '2026-09', 'wait' => 1]))
            ->assertOk()
            ->assertViewHas('rows', fn ($rows) => $ids($rows) === [$waiting->id]);
    }

    /**
     * Карточка показывает вопрос целиком: суммы, ответ бухгалтера, файл сверки для окна просмотра
     * и кнопки решения. После решения страница вернётся к этой карточке.
     */
    public function test_card_lets_the_chief_decide_and_open_files(): void
    {
        $osv     = $this->service('ОСВ', 5, AutoAuditRunner::REF_BALANCE_SHEET);
        $client  = $this->client();
        $log     = $this->task($client, $this->item($client, $osv), 10, 'completed');
        $doc     = $log->documents()->create(['path' => "buh_task_documents/{$log->id}/osv.xlsx", 'name' => 'osv-sentyabr.xlsx']);
        $result  = $this->auditRow($client, '1', [['side' => 'osv', 'label' => 'ОСВ', 'name' => 'osv-sentyabr.xlsx', 'document_id' => $doc->id, 'log_id' => $log->id]]);
        $finding = $this->answered($result, 'Налог на счёте 3490');
        $this->tenant->setAutoAuditEnabled(true);

        $this->asVendor()->get(route('month-closing.card', [$client->id, 'month' => '2026-09']))
            ->assertOk()
            ->assertSee('Ждёт руководителя')
            ->assertSee('Ждёт вашего решения')
            ->assertSee('Налог на счёте 3490')
            ->assertSee('osv-sentyabr.xlsx')
            ->assertSee('data-doc=', false)
            ->assertSee(route('auto-audit.findings.accept', $finding), false)
            ->assertSee('data-keep-card="' . $client->id . '|2026-09"', false);
    }

    /** Ответа ещё нет: ход бухгалтера, кнопок решения в карточке нет. */
    public function test_card_has_no_decision_while_the_accountant_has_not_answered(): void
    {
        $osv    = $this->service('ОСВ', 5, AutoAuditRunner::REF_BALANCE_SHEET);
        $client = $this->client();
        $this->task($client, $this->item($client, $osv), 10, 'completed');
        $this->auditRow($client);
        $this->tenant->setAutoAuditEnabled(true);

        $this->asVendor()->get(route('month-closing.card', [$client->id, 'month' => '2026-09']))
            ->assertOk()
            ->assertSee('Ждёт ответа бухгалтера')
            ->assertDontSee('auto-audit/findings', false);
    }

    /**
     * «Открыть в автоаудите»: один вопрос в месяце ведёт прямо на его строку во «Все сверки»,
     * несколько ведут на «Все сверки» только по этому клиенту (вкладка «По клиентам» скрыта
     * с 15.12.2026). Период у них один, значит он.
     */
    public function test_auto_audit_link_points_at_the_question_or_the_client(): void
    {
        $osv    = $this->service('ОСВ', 5, AutoAuditRunner::REF_BALANCE_SHEET);
        $client = $this->client();
        $this->task($client, $this->item($client, $osv), 10, 'completed');
        $first = AutoAuditResult::create([
            'client_id' => $client->id, 'rule' => '1', 'period_from' => '2026-09-01', 'period_to' => '2026-09-30',
            'outcome' => AutoAuditResult::MISMATCH, 'left_value' => 1000, 'right_value' => 500, 'difference' => 500, 'sources' => [],
        ]);
        $this->tenant->setAutoAuditEnabled(true);

        $html = $this->asVendor()->get(route('month-closing.card', [$client->id, 'month' => '2026-09']))
            ->assertOk()->assertSee('Открыть в автоаудите')->getContent();

        $this->assertStringContainsString('row=' . $first->id, $html);
        $this->assertStringContainsString('#result-' . $first->id, $html);
        $this->assertStringNotContainsString('client=' . $client->id, $html);

        AutoAuditResult::create([
            'client_id' => $client->id, 'rule' => '4', 'period_from' => '2026-09-01', 'period_to' => '2026-09-30',
            'outcome' => AutoAuditResult::MISMATCH, 'left_value' => 300, 'right_value' => 200, 'difference' => 100, 'sources' => [],
        ]);

        $html = $this->asVendor()->get(route('month-closing.card', [$client->id, 'month' => '2026-09']))
            ->assertOk()->assertSee('Открыть в автоаудите')->getContent();

        $this->assertStringContainsString(e(route('auto-audit.index', ['period' => '2026-09-01..2026-09-30', 'client' => $client->id])), $html);
        $this->assertStringNotContainsString('row=', $html);
        $this->assertStringNotContainsString('auto-audit/clients', $html);
    }

    /** Ссылку видит руководитель, которому открыт автоаудит: флаг «По клиентам» не нужен. */
    public function test_manager_gets_the_auto_audit_link_without_clients_tab(): void
    {
        $osv    = $this->service('ОСВ', 5, AutoAuditRunner::REF_BALANCE_SHEET);
        $client = $this->client();
        $this->task($client, $this->item($client, $osv), 10, 'completed');
        AutoAuditResult::create([
            'client_id' => $client->id, 'rule' => '1', 'period_from' => '2026-09-01', 'period_to' => '2026-09-30',
            'outcome' => AutoAuditResult::MISMATCH, 'left_value' => 1000, 'right_value' => 500, 'difference' => 500, 'sources' => [],
        ]);
        $this->tenant->setAutoAuditEnabled(true);
        $this->tenant->setMonthClosingEnabled(true);

        $manager = $this->employee(Role::MANAGER, 'manager.' . $this->tenant->id)->fresh();

        $this->actingAs($manager, 'employee')->get(route('month-closing.card', [$client->id, 'month' => '2026-09']))
            ->assertOk()
            ->assertSee('Открыть в автоаудите');
    }

    /**
     * ОСВ и форма 161 сданы, а пары нет: ОСВ на деле за прошлый год. Раньше это видела только
     * вкладка «По клиентам», с 15.12.2026 карточка месяца: оранжевый «?» и прочитанные периоды.
     */
    public function test_card_shows_files_when_audit_could_not_pair_them(): void
    {
        $client = $this->client();
        $osv    = $this->task($client, $this->item($client, $this->service('ОСВ', 5, AutoAuditRunner::REF_BALANCE_SHEET)), 10, 'completed');
        $form   = $this->task($client, $this->item($client, $this->service('Форма 161', 5, AutoAuditRunner::REF_FORM_161)), 10, 'completed');

        foreach ([[$osv, 'осв.pdf', '2025-09-01', '2025-09-30', 'osv'], [$form, 'форма.pdf', '2026-09-01', '2026-09-30', 'f161']] as [$log, $name, $from, $to, $side]) {
            $document = $log->documents()->create(['path' => "buh_task_documents/{$log->id}/{$name}", 'name' => $name]);
            \App\Models\AutoAuditDocumentRead::create([
                'document_id' => $document->id, 'client_id' => $client->id, 'side' => $side,
                'path' => $document->path, 'period_from' => $from, 'period_to' => $to, 'status' => 'found',
            ]);
        }

        // Прогон был после закрытия задач: иначе месяц ждал бы ночной проверки.
        AutoAuditResult::create([
            'client_id' => $this->client()->id, 'rule' => '4', 'period_from' => '2026-06-01', 'period_to' => '2026-06-30',
            'outcome' => AutoAuditResult::MATCHED, 'left_value' => 1, 'right_value' => 1, 'difference' => 0, 'sources' => [],
        ]);
        $this->tenant->setAutoAuditEnabled(true);

        $this->asVendor()->get(route('month-closing.card', [$client->id, 'month' => '2026-09']))
            ->assertOk()
            ->assertSee('Автоаудит не смог сверить')
            ->assertSee('периоды в документах не совпали')
            ->assertSee('осв.pdf</b>, прочитан как сентябрь 2025', false)
            ->assertSee('форма.pdf</b>, прочитан как сентябрь 2026', false)
            ->assertDontSee('Вопросов автоаудита нет')
            // Строк сверки нет: во «Все сверки» вести не к чему.
            ->assertDontSee('Открыть в автоаудите');
    }

    public function test_handed_log_does_not_count(): void
    {
        $client = $this->client();
        $item   = $this->item($client, $this->bank);
        // Передали другому: эта запись не в счёт, задача ещё открыта.
        $this->task($client, $item, 10, BuhTaskLog::STATUS_HANDED);

        $this->assertSame(MonthClosingBoard::OVERDUE, $this->statusOf($client, '2026-09'));
    }

    /** Журнал без даты в расписании (расписание поменяли) всё равно работа месяца. */
    public function test_log_outside_the_schedule_still_counts(): void
    {
        Periodicity::firstOrCreate(['name' => 'Ежеквартально'], ['kind' => 'quarterly']);

        $client    = $this->client();
        $this->task($client, $this->item($client, $this->bank), 10, 'completed');
        $quarterly = Service::create([
            'name' => 'Квартальный ' . uniqid(), 'periodicity' => 'Ежеквартально',
            'start_month' => [3, 6, 9, 12], 'start_day' => [5], 'is_active' => true,
        ]);
        $this->task($client, $this->item($client, $quarterly), 10, 'running');

        $cell = $this->cell($client, '2026-09');

        $this->assertSame(MonthClosingBoard::OVERDUE, $cell['status']);
        $this->assertCount(2, $cell['tasks']);
    }

    /** Запись после окончания обслуживания не создаёт месяц (счёт ушедшему, ШД Айсу). */
    public function test_log_after_service_end_does_not_count(): void
    {
        $client = $this->client(['service_end_date' => '2026-09-02']);
        $item   = $this->item($client, $this->bank);
        $this->task($client, $item, 8, 'completed');
        $this->task($client, $item, 10, 'review');

        $this->assertSame(MonthClosingBoard::CLOSED, $this->statusOf($client, '2026-07'));
        $this->assertSame(MonthClosingBoard::NONE, $this->statusOf($client, '2026-09'));
        $this->assertSame(MonthClosingBoard::NONE, $this->tableStatusOf($client, '2026-09'));
    }

    /** БП убрали в архив или он ещё не начал действовать: БухЗадачник задач не даёт, не ждём и мы. */
    public function test_archived_or_not_yet_started_bp_is_not_awaited(): void
    {
        $client = $this->client();
        $this->task($client, $this->item($client, $this->bank), 8, 'completed');
        $this->task($client, $client->estimates()->first()->items()->first(), 10, 'completed');

        $archived = $this->service('Реестр работников');
        $archived->forceFill(['archived_at' => '2026-08-31'])->save();
        $archivedItem = $this->item($client, $archived);

        $fresh = $this->service('Сверка с реестром ЭСФ');
        $fresh->forceFill(['active_from' => '2026-09-01'])->save();
        $freshItem = $this->item($client, $fresh);

        // Июль: архивный БП ещё работал, его задачу за август ждём, новый БП ещё нет.
        $july = array_column(array_filter($this->cell($client, '2026-07')['tasks'], fn ($t) => !$t['done']), 'name');
        $this->assertSame([$archivedItem->name], $july);

        // Сентябрь: наоборот.
        $september = array_column(array_filter($this->cell($client, '2026-09')['tasks'], fn ($t) => !$t['done']), 'name');
        $this->assertSame([$freshItem->name], $september);
    }

    /** Задачу закрыл один, а другой позже нажал «Старт»: закрытая запись главнее. */
    public function test_finished_log_wins_over_a_later_paused_one(): void
    {
        $client = $this->client();
        $item   = $this->item($client, $this->bank);
        $this->task($client, $item, 10, 'completed');
        $this->task($client, $item, 10, 'paused')->update(['employee_id' => $this->employee(Role::ACCOUNTANT)->id]);

        $this->assertSame(MonthClosingBoard::CLOSED, $this->statusOf($client, '2026-09'));
        $this->assertSame(MonthClosingBoard::CLOSED, $this->tableStatusOf($client, '2026-09'));
        $this->assertCount(1, $this->cell($client, '2026-09')['tasks']);

        // То же, если у брошенной записи проставлен срок.
        $this->task($client, $item, 9, 'completed');
        $this->task($client, $item, 9, 'paused')->update([
            'employee_id' => $this->employee(Role::ACCOUNTANT)->id, 'due_date' => '2026-09-05',
        ]);
        $this->assertSame(MonthClosingBoard::CLOSED, $this->statusOf($client, '2026-08'));
        $this->assertCount(1, $this->cell($client, '2026-08')['tasks']);
    }

    /** Брошенная запись за месяц до старта сметы месяц не держит, сданная работа видна. */
    public function test_unfinished_log_before_the_estimate_start_does_not_count(): void
    {
        $client = $this->client();
        $item   = $this->item($client, $this->bank);
        Estimate::where('client_id', $client->id)->update(['created_at' => '2026-08-31 11:00:00']);

        $log = $this->task($client, $item, 8, 'paused');
        $this->assertSame(MonthClosingBoard::NONE, $this->statusOf($client, '2026-07'));

        $log->update(['status' => 'completed']);
        $this->assertSame(MonthClosingBoard::CLOSED, $this->statusOf($client, '2026-07'));

        // Начатую после старта ждём как раньше.
        $this->task($client, $item, 9, 'paused');
        $this->assertSame(MonthClosingBoard::OVERDUE, $this->statusOf($client, '2026-08'));
    }

    // ── Чей месяц ─────────────────────────────────────────────────────────

    public function test_responsible_change_is_recorded(): void
    {
        $first  = $this->employee(Role::HEAD_ACCOUNTANT);
        $second = $this->employee(Role::HEAD_ACCOUNTANT);

        $client = $this->client(['responsible_employee_id' => $first->id]);
        $client->update(['name' => 'Другое имя ' . uniqid()]);
        $client->update(['responsible_employee_id' => $second->id]);

        $changes = ClientResponsibleChange::where('client_id', $client->id)->orderBy('id')->get();

        $this->assertCount(1, $changes, 'Только смена: создание и правка имени не в счёт');
        $this->assertSame([$first->id, $second->id], [(int) $changes[0]->previous_employee_id, (int) $changes[0]->employee_id]);
        $this->assertSame($this->tenant->id, (int) $changes[0]->tenant_id);
    }

    /** Месяц засчитывается тому, кто вёл клиента в срок закрытия, а не нынешнему. */
    public function test_month_belongs_to_whoever_led_the_client_at_the_deadline(): void
    {
        $before = $this->employee(Role::HEAD_ACCOUNTANT);
        $after  = $this->employee(Role::HEAD_ACCOUNTANT);

        Carbon::setTestNow('2026-09-01 12:00:00');
        $client = $this->client(['responsible_employee_id' => $before->id]);
        $this->task($client, $this->item($client, $this->bank), 10, 'completed');

        // Передали 20 октября: срок сентября (05.10) уже прошёл, срок октября (05.11) впереди.
        Carbon::setTestNow('2026-10-20 12:00:00');
        $client->update(['responsible_employee_id' => $after->id]);

        Carbon::setTestNow('2026-11-10 12:00:00');

        $this->assertSame($before->id, $this->cell($client, '2026-09')['chief']);
        $this->assertSame($after->id, $this->cell($client, '2026-10')['chief']);

        $this->asVendor()->get(route('month-closing.index', ['month' => '2026-09']))
            ->assertOk()
            ->assertViewHas('chiefs', fn ($chiefs) => $chiefs->pluck('id')->all() === [$before->id]);
    }

    /** До истории передач: новичку не засчитывается месяц, срок которого прошёл до его прихода. */
    public function test_newcomer_does_not_get_months_before_they_joined(): void
    {
        $newcomer = $this->employee(Role::HEAD_ACCOUNTANT, null, '2026-11-02 09:00:00');
        $client   = $this->client(['responsible_employee_id' => $newcomer->id]);
        // Клиента передали до того, как стали записывать историю: записей нет.
        $this->task($client, $this->item($client, $this->bank), 10, 'completed');

        $september = $this->cell($client, '2026-09');
        $this->assertNull($september['chief']);
        $this->assertTrue($september['chiefUnknown']);

        // Октябрь закрывают до 05.11, а она пришла 02.11: её месяц.
        $this->assertSame($newcomer->id, $this->cell($client, '2026-10')['chief']);

        $this->asVendor()->get(route('month-closing.index', ['month' => '2026-09']))
            ->assertOk()
            ->assertSee('Не определён')
            ->assertViewHas('chiefs', fn ($chiefs) => $chiefs->pluck('key')->all() === ['unknown']);
    }

    // ── Страница и карточка ───────────────────────────────────────────────

    public function test_tiles_count_closed_clients_by_chief(): void
    {
        $chief = $this->employee(Role::HEAD_ACCOUNTANT);
        $chief->update(['full_name' => 'Динара Главбухова']);

        $closed = $this->client(['responsible_employee_id' => $chief->id]);
        $this->task($closed, $this->item($closed, $this->bank), 10, 'completed');
        $open = $this->client(['responsible_employee_id' => $chief->id]);
        $this->item($open, $this->bank);

        $this->asVendor()->get(route('month-closing.index', ['month' => '2026-09']))
            ->assertOk()
            ->assertSee('50%')
            ->assertSee('1 из 2 закрыто')
            ->assertSee($closed->name)
            ->assertSee($open->name);

        $this->asVendor()->get(route('month-closing.index', ['month' => '2026-09', 'chief' => $chief->id]))
            ->assertOk()->assertSee($open->name);
    }

    /** Главбух, у которого в выбранном месяце нет клиентов с задачами, чипом не показывается. */
    public function test_chief_without_clients_in_the_month_is_hidden(): void
    {
        $active = $this->employee(Role::HEAD_ACCOUNTANT);
        $fired = $this->employee(Role::HEAD_ACCOUNTANT);

        $this->item($this->client(['responsible_employee_id' => $active->id]), $this->bank);
        // Обслуживание остановлено в конце июля: задачи были только за июнь.
        $stopped = $this->client(['responsible_employee_id' => $fired->id, 'service_end_date' => '2026-07-31']);
        $this->item($stopped, $this->bank);

        $chiefIds = fn (string $month) => $this->asVendor()->get(route('month-closing.index', ['month' => $month]))
            ->assertOk()->viewData('chiefs')->pluck('id')->all();

        $this->assertSame([$active->id], $chiefIds('2026-08'));
        $this->assertEqualsCanonicalizing([$active->id, $fired->id], $chiefIds('2026-06'));

        // Выбранный чип не пропадает, даже если клиентов в месяце нет: иначе его не снять.
        $this->assertContains($fired->id, $this->asVendor()
            ->get(route('month-closing.index', ['month' => '2026-08', 'chief' => $fired->id]))
            ->viewData('chiefs')->pluck('id')->all());
    }

    public function test_card_lists_open_tasks_and_marks_what_is_not_connected(): void
    {
        $client = $this->client();
        $this->item($client, $this->bank);
        $this->task($client, $this->item($client, $this->service('Зарплата')), 10, 'completed');

        $this->asVendor()->get(route('month-closing.card', [$client->id, 'month' => '2026-09']))
            ->assertOk()
            ->assertSee('Открыт, срок прошёл')
            ->assertSee('срок закрытия 05.10')
            ->assertSee('Не все сметные задачи закрыты')
            ->assertSee($this->bank->name)
            ->assertSee('Принято 1 из 2')
            ->assertDontSee('Принятые задачи')
            // Условий, которых у фирмы нет, в карточке нет совсем: ни ручного аудита, ни автоаудита.
            ->assertDontSee('data-section="manual-audit"', false)
            ->assertDontSee('data-section="auto-audit"', false);

        $this->tenant->setAutoAuditEnabled(true);

        $this->asVendor()->get(route('month-closing.card', [$client->id, 'month' => '2026-09']))
            ->assertOk()
            ->assertSee('Вопросов автоаудита нет');
    }

    // ── Налоги и отчётность ───────────────────────────────────────────────

    /** Задачи группы считаются отдельно, правило закрытия то же. «ё» и «е» одна группа. */
    public function test_tax_group_tasks_are_counted_separately(): void
    {
        $this->tenant->setMonthClosingTaxesEnabled(true);

        $client = $this->client();
        $report = $this->service('ФНО 200');
        $report->update(['service_group' => 'Налоги и отчётность']);
        $pay = $this->service('Оплата налогов');
        $pay->update(['service_group' => ' налоги и  ОТЧЕТНОСТЬ']);
        $other = $this->service('Выгрузка 1С');
        $other->update(['service_group' => 'Прочее']);

        $this->task($client, $this->item($client, $report), 10, 'completed');
        $this->task($client, $this->item($client, $pay), 10, 'review');
        $this->task($client, $this->item($client, $other), 10, 'running');

        $cell = $this->cell($client, '2026-09');

        $this->assertSame(MonthClosingBoard::OVERDUE, $cell['status']);
        $this->assertSame(['total' => 2, 'done' => 1], $cell['taxes']);
        $this->assertSame(['не сданы налоги и отчёты', '1 задача не закрыта'], $cell['reasons']);

        $this->asVendor()->get(route('month-closing.card', [$client->id, 'month' => '2026-09']))
            ->assertOk()
            ->assertSee('Не все налоги и отчёты сданы')
            ->assertSee('Сдано 1 из 2')
            ->assertSee('на проверке у главбуха')
            ->assertSee('Принято 1 из 3');
    }

    public function test_month_with_tax_tasks_accepted_closes_as_before(): void
    {
        $this->tenant->setMonthClosingTaxesEnabled(true);

        $client = $this->client();
        $report = $this->service('ФНО 910');
        $report->update(['service_group' => 'Налоги и отчетность']);
        $this->task($client, $this->item($client, $report), 10, 'completed');
        $this->task($client, $this->item($client, $this->bank), 10, 'completed');

        $cell = $this->cell($client, '2026-09');
        $this->assertSame(MonthClosingBoard::CLOSED, $cell['status']);
        $this->assertSame(['total' => 1, 'done' => 1], $cell['taxes']);

        $this->asVendor()->get(route('month-closing.card', [$client->id, 'month' => '2026-09']))
            ->assertSee('Налоги и отчёты сданы');
    }

    public function test_month_without_tax_tasks_says_so(): void
    {
        $this->tenant->setMonthClosingTaxesEnabled(true);
        $this->service('ФНО 200')->update(['service_group' => 'Налоги и отчетность']);

        $client = $this->client();
        $this->task($client, $this->item($client, $this->bank), 10, 'completed');

        $this->assertSame(['total' => 0, 'done' => 0], $this->cell($client, '2026-09')['taxes']);
        $this->asVendor()->get(route('month-closing.card', [$client->id, 'month' => '2026-09']))
            ->assertSee('В этом месяце отчётов и налогов нет');
    }

    public function test_taxes_hidden_without_flag_and_grey_without_group(): void
    {
        $client = $this->client();
        $report = $this->service('ФНО 200');
        $report->update(['service_group' => 'Налоги и отчетность']);
        $this->task($client, $this->item($client, $report), 10, 'running');

        // Флага нет: всё как раньше.
        $cell = $this->cell($client, '2026-09');
        $this->assertNull($cell['taxes']);
        $this->assertSame(['1 задача не закрыта'], $cell['reasons']);
        $this->asVendor()->get(route('month-closing.card', [$client->id, 'month' => '2026-09']))
            ->assertDontSee('data-section="taxes"', false);

        // Флаг есть, а группы ни в одном БП нет: блока тоже нет.
        $this->tenant->setMonthClosingTaxesEnabled(true);
        $report->update(['service_group' => 'Отчеты']);

        $this->asVendor()->get(route('month-closing.card', [$client->id, 'month' => '2026-09']))
            ->assertDontSee('data-section="taxes"', false);
    }

    public function test_taxes_flag_command(): void
    {
        $this->artisan('month-closing:access', ['--tenant' => $this->tenant->id, '--taxes-on' => true])
            ->expectsOutputToContain('строка «Налоги и отчетность» показана')
            ->assertSuccessful();
        $this->assertTrue($this->tenant->fresh()->monthClosingTaxesEnabled());
        $this->assertFalse($this->tenant->fresh()->monthClosingEnabled());

        $this->artisan('month-closing:access', ['--tenant' => $this->tenant->id, '--taxes-on' => true, '--taxes-off' => true])->assertFailed();

        $this->artisan('month-closing:access', ['--tenant' => $this->tenant->id, '--taxes-off' => true])->assertSuccessful();
        $this->assertFalse($this->tenant->fresh()->monthClosingTaxesEnabled());
    }

    public function test_query_count_does_not_grow_with_clients(): void
    {
        $count = function (int $clients): int {
            for ($i = 0; $i < $clients; $i++) {
                $client = $this->client();
                $this->task($client, $this->item($client, $this->bank), 10, $i % 2 ? 'completed' : 'running');
            }

            DB::flushQueryLog();
            DB::enableQueryLog();
            (new MonthClosingBoard(CarbonImmutable::now()->startOfDay()))->build(MonthClosingBoard::window(CarbonImmutable::parse('2026-09-01'), CarbonImmutable::now()));
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };

        $five  = $count(5);
        $fifty = $count(45);

        $this->assertSame($five, $fifty);
    }

    // ── Помощники ─────────────────────────────────────────────────────────

    /** Расхождение автоаудита за сентябрь. */
    private function auditRow(Client $client, string $rule = '1', array $sources = []): AutoAuditResult
    {
        return AutoAuditResult::create([
            'client_id' => $client->id, 'rule' => $rule, 'period_from' => '2026-09-01', 'period_to' => '2026-09-30',
            'outcome' => AutoAuditResult::MISMATCH, 'left_value' => 1000, 'right_value' => 500, 'difference' => 500, 'sources' => $sources,
        ]);
    }

    /** Бухгалтер объяснил расхождение: ход руководителя. */
    private function answered(AutoAuditResult $result, string $body = 'Предоплата'): AutoAuditFinding
    {
        $finding = AutoAuditFinding::create(['client_id' => $result->client_id, 'key' => $result->key(), 'opened_at' => now()]);
        $finding->messages()->create([
            'result_id' => $result->id, 'employee_id' => $this->admin->id, 'kind' => AutoAuditFindingMessage::EXPLAINED, 'body' => $body,
        ]);

        return $finding;
    }

    private function cell(Client $client, string $month): array
    {
        $today = CarbonImmutable::now()->startOfDay();
        $data  = (new MonthClosingBoard($today))->build(MonthClosingBoard::window(CarbonImmutable::parse($month . '-01'), $today), $client->id);
        $row   = $data['rows'][0] ?? null;
        $this->assertNotNull($row, 'Клиента нет в таблице');

        return $row['cells'][$month];
    }

    /** Статус из расчёта всей таблицы, а не карточки одного клиента. */
    private function tableStatusOf(Client $client, string $month): string
    {
        $today = CarbonImmutable::now()->startOfDay();
        $rows  = (new MonthClosingBoard($today))->build(MonthClosingBoard::window(CarbonImmutable::parse($month . '-01'), $today))['rows'];
        $row   = collect($rows)->firstWhere('client.id', $client->id);
        $this->assertNotNull($row, 'Клиента нет в таблице');

        return $row['cells'][$month]['status'];
    }

    private function statusOf(Client $client, string $month): string
    {
        return $this->cell($client, $month)['status'];
    }

    /** Сотрудник «работает давно»: появился в системе в начале года, раньше всех сроков. */
    private function employee(string $role, ?string $login = null, string $since = '2026-01-01 00:00:00'): Employee
    {
        $employee = Employee::firstOrCreate(
            ['email' => 'month.closing.' . ($login ?? $role . '.' . uniqid()) . '@example.com'],
            [
                'full_name' => 'Сотрудник ' . $role, 'position' => $role, 'password' => 'secret123',
                'role_id' => Role::where('name', $role)->value('id'),
                'status' => Employee::STATUS_ACTIVE,
            ],
        );

        if ($employee->wasRecentlyCreated) {
            $employee->forceFill(['created_at' => $since])->saveQuietly();
        }

        return $employee;
    }

    private function asVendor(): static
    {
        return $this->actingAs($this->admin, 'employee')->withSession([
            'vendor.tenant_id'   => $this->tenant->id,
            'vendor.tenant_name' => $this->tenant->name,
            'vendor.last_seen'   => now()->timestamp,
        ]);
    }

    private function service(string $name, int $day = 5, ?int $ref = null): Service
    {
        return Service::create([
            'name' => $name . ' ' . uniqid(), 'periodicity' => 'Ежемесячно',
            'start_month' => [], 'start_day' => [$day], 'is_active' => true,
            'reference_id' => $ref,
        ]);
    }

    private function client(array $attributes = []): Client
    {
        return Client::create(array_merge([
            'name' => 'ООО Клиент ' . uniqid(),
            'inn'  => '0210120253' . str_pad((string) (++self::$inn), 4, '0', STR_PAD_LEFT),
            'responsible_employee_id' => $this->admin->id,
            'accounting_method' => Client::ACCOUNTING_CASH,
            'serves_accounting' => true, 'serves_tax' => true, 'serves_payroll' => true,
        ], $attributes));
    }

    private function item(Client $client, Service $service): EstimateItem
    {
        $estimate = Estimate::firstOrCreate(['client_id' => $client->id], ['total' => 0]);

        // Месяц создания сметы холостой: смета «заведена» весной, задачи идут всё окно.
        if ($estimate->wasRecentlyCreated) {
            $estimate->forceFill(['created_at' => '2026-03-01 00:00:00'])->saveQuietly();
        }

        return $estimate->items()->create([
            'service_id' => $service->id, 'type' => 'recurring', 'name' => $service->name,
            'periodicity' => $service->periodicity, 'cost' => 0, 'quantity' => 1, 'total' => 0, 'sort_order' => 0,
        ]);
    }

    private function task(Client $client, EstimateItem $item, int $month, string $status): BuhTaskLog
    {
        return BuhTaskLog::create([
            'employee_id' => $this->admin->id, 'client_id' => $client->id, 'estimate_item_id' => $item->id,
            'year' => 2026, 'month' => $month, 'status' => $status,
            'completed_at' => $status === 'completed' ? '2026-10-06 10:00:00' : null,
        ]);
    }

    private function remark(Client $client, BuhTaskLog $log, string $comment = 'Ошибка в проводке'): AuditTaskReview
    {
        $audit = Audit::create([
            'client_id' => $client->id, 'auditor_id' => $this->admin->id,
            'period_start' => '2026-09-01', 'period_end' => '2026-09-30', 'status' => Audit::STATUS_IN_PROGRESS,
        ]);

        return AuditTaskReview::create([
            'audit_id' => $audit->id, 'buh_task_log_id' => $log->id, 'task_name' => 'Задача',
            'verdict' => AuditTaskReview::VERDICT_FINDING, 'severity' => 'major', 'comment' => $comment,
        ]);
    }
}
