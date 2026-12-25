<?php

namespace Tests\Feature;

use App\Models\AutoAuditFinding;
use App\Models\AutoAuditResult;
use App\Models\BuhTaskLog;
use App\Models\Client;
use App\Models\Employee;
use App\Models\Estimate;
use App\Models\EstimateItem;
use App\Models\Periodicity;
use App\Models\Role;
use App\Models\Service;
use App\Models\TaxSystem;
use App\Models\Tenant;
use App\Services\AutoAudit\AutoAuditRunner;
use App\Services\AutoAudit\BalanceSheetReader;
use App\Services\AutoAudit\DocumentPeriod;
use App\Services\AutoAudit\DocumentValue;
use App\Services\AutoAudit\EsfRegistryReader;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Проверка №14: остатки на конец периода внутри одной ОСВ.
 *
 * Читалка подменена: сами остатки проверяет BalanceSheetReaderTest. Здесь важно, кто попадает
 * в проверку, что строка есть без второго документа и что видят люди.
 */
class AutoAuditClosingBalanceTest extends TestCase
{
    use DatabaseTransactions;

    private Tenant $tenant;
    private Employee $admin;
    private Service $osvService;
    private Service $esfService;

    private static int $innCounter = 0;

    /** Имя файла => ['month' => [год, месяц], 'accounts' => [счёт => оборот]]. */
    private array $sheets = [];

    /** Имя файла => DocumentValue, который отдаст читалка реестра. */
    private array $registries = [];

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

        Storage::fake('local');
        Periodicity::firstOrCreate(['name' => 'Ежемесячно'], ['kind' => 'monthly']);

        $this->tenant = Tenant::create([
            'name'   => 'Фирма реестра ЭСФ ' . uniqid(),
            'slug'   => 'autoaudit-esf-' . uniqid(),
            'status' => Tenant::STATUS_ACTIVE,
        ]);
        TenantContext::set($this->tenant);

        $this->admin = Employee::create([
            'full_name' => 'Админ реестра', 'position' => 'Администратор',
            'email' => 'esf.' . uniqid() . '@example.com', 'password' => 'secret123',
            'role_id' => Role::where('name', Role::ADMIN)->value('id'),
            'status' => Employee::STATUS_ACTIVE,
        ]);

        $this->osvService = $this->service('Закрытие месяца и формирование ОСВ', AutoAuditRunner::REF_BALANCE_SHEET);
        $this->esfService = $this->service('Сверка дохода с реестром ЭСФ', AutoAuditRunner::REF_ESF_REGISTRY);

        $test = $this;

        $this->app->instance(BalanceSheetReader::class, new class($test) extends BalanceSheetReader {
            public function __construct(private AutoAuditClosingBalanceTest $test) {}

            public function turnover(string $path, string $account, string $side = 'credit'): DocumentValue
            {
                return $this->test->fakeSheet(basename($path), $account);
            }

            public function closingIssues(string $path): DocumentValue
            {
                return $this->test->fakeClosing(basename($path));
            }
        });

        $this->app->instance(EsfRegistryReader::class, new class($test) extends EsfRegistryReader {
            public function __construct(private AutoAuditClosingBalanceTest $test) {}

            public function sales(string $path): DocumentValue
            {
                return $this->test->fakeRegistry(basename($path));
            }
        });
    }

    protected function tearDown(): void
    {
        TenantContext::forget();

        parent::tearDown();
    }

    public function fakeSheet(string $file, string $account): DocumentValue
    {
        $sheet = $this->sheets[$file] ?? null;

        if (!$sheet) {
            return DocumentValue::wrongDocument('Это не оборотно-сальдовая ведомость');
        }

        $period = DocumentPeriod::of(...$sheet['month']);

        return array_key_exists($account, $sheet['accounts'])
            ? DocumentValue::found($sheet['accounts'][$account], [], $period)
            : DocumentValue::notFound("В ведомости нет счёта {$account}", [], $period);
    }

    public function fakeRegistry(string $file): DocumentValue
    {
        return $this->registries[$file] ?? DocumentValue::wrongDocument('Это не реестр ЭСФ: нет вкладки «Информация по поставкам» (приложение 01)');
    }

    /** Имя файла => ответ читалки про остатки на конец. */
    private array $closings = [];

    public function fakeClosing(string $file): DocumentValue
    {
        return $this->closings[$file] ?? DocumentValue::wrongDocument('Это не оборотно-сальдовая ведомость');
    }

    private function sheet(Client $client, string $file, array $issues, float $total, array $month = [2026, 12]): void
    {
        $this->closings[$file] = DocumentValue::found($total, ['остатки' => $issues], DocumentPeriod::of(...$month));
        $this->attachSheet($client, $file, ['6110' => 1000.00], $month);
    }

    public function test_bad_balances_make_one_question_with_the_whole_list(): void
    {
        $client = $this->client('patent');   // режим любой
        $this->sheet($client, 'osv.xlsx', ['0000: остаток 50,00 по дебету', '1110: отрицательный остаток -5,00'], 55.0);

        $row = $this->rule14($this->runAudit())->sole();

        $this->assertSame(AutoAuditResult::MISMATCH, $row->outcome);
        $this->assertSame('0000: остаток 50,00 по дебету. 1110: отрицательный остаток -5,00', $row->reason);
        $this->assertSame(['55.00', null, null], [$row->left_value, $row->right_value, $row->difference]);
        $this->assertSame(1, AutoAuditFinding::where('key', $row->key())->count());

        $this->actingAs($this->admin, 'employee');
        $question = app(\App\Services\AutoAudit\AutoAuditQuestions::class)->forEmployee($this->admin)->first();
        $front    = app(\App\Services\AutoAudit\AutoAuditQuestions::class)->toFront($question);
        $this->assertTrue($front['sheet_only']);
        $this->assertNull($front['difference']);
    }

    public function test_clean_sheet_matches_without_a_second_document(): void
    {
        $this->esfService->update(['reference_id' => null]);   // в фирме размечена только ОСВ
        $this->sheet($this->client(null), 'osv.xlsx', [], 0.0);

        $row = $this->rule14($this->runAudit())->sole();

        $this->assertSame(AutoAuditResult::MATCHED, $row->outcome);
        $this->assertNull($row->reason);
        $this->assertSame(0, AutoAuditFinding::where('key', $row->key())->count());
    }

    public function test_changed_balance_is_a_new_verdict(): void
    {
        $client = $this->client('usn_en');
        $this->sheet($client, 'osv.xlsx', ['0000: остаток 50,00 по дебету'], 50.0);
        $first = $this->rule14($this->runAudit())->sole();

        $this->closings['osv.xlsx'] = DocumentValue::found(70.0, ['остатки' => ['0000: остаток 70,00 по дебету']], DocumentPeriod::of(2026, 12));
        $second = $this->rule14($this->runAudit())->sole();

        $this->assertNotSame($first->id, $second->id, 'Объяснение прошлого остатка прикрыло бы новый');
    }

    public function test_uncertain_sheet_is_unverified(): void
    {
        $client = $this->client('usn_en');
        $this->sheet($client, 'osv.xlsx', [], 0.0);
        $this->closings['osv.xlsx'] = DocumentValue::uncertain('Не нашли колонки', [], DocumentPeriod::of(2026, 12));

        $row = $this->rule14($this->runAudit())->sole();

        $this->assertSame(AutoAuditResult::UNVERIFIED, $row->outcome);
        $this->assertNull($row->left_value);
    }

    public function test_november_and_partial_service_are_skipped(): void
    {
        $this->sheet($this->client('usn_en'), 'nov.xlsx', ['0000: остаток 50,00 по дебету'], 50.0, [2026, 11]);

        $partial = $this->client('usn_en');
        $partial->update(['serves_payroll' => false]);
        $this->sheet($partial, 'dec.xlsx', ['0000: остаток 50,00 по дебету'], 50.0);

        $this->assertCount(0, $this->rule14($this->runAudit()));
    }

    public function test_pages_show_the_balances_and_accounts_cannot_be_changed(): void
    {
        $this->sheet($this->client('usn_en'), 'osv.xlsx', ['0000: остаток 50,00 по дебету'], 50.0);
        $this->runAudit();

        $this->tenant->forceFill(['settings' => array_merge($this->tenant->settings ?? [], ['auto_audit' => true])])->save();
        $director = Employee::create([
            'full_name' => 'Руководитель', 'position' => 'Руководитель',
            'email' => 'dir.' . uniqid() . '@example.com', 'password' => 'secret123',
            'role_id' => Role::where('name', Role::MANAGER)->value('id'), 'status' => Employee::STATUS_ACTIVE,
        ]);
        $this->actingAs($director, 'employee');

        $this->get(route('auto-audit.index'))->assertOk()->assertSee('0000: остаток 50,00 по дебету');
        $this->get(route('settings.auto-audit'))->assertOk()->assertSee('Общие для всех фирм');
        $this->post(route('settings.auto-audit.update', 14), ['accounts' => '1110'])->assertNotFound();
    }

    // ---------------------------------------------------------------------------------

    private function runAudit(): Collection
    {
        app(AutoAuditRunner::class)->run();

        return AutoAuditResult::current()->orderBy('id')->get();
    }

    private function rule14(Collection $rows): Collection
    {
        return $rows->filter(fn (AutoAuditResult $row) => $row->rule === '14')->values();
    }

    private function service(string $name, int $referenceId): Service
    {
        return Service::create([
            'name' => $name . ' ' . uniqid(), 'periodicity' => 'Ежемесячно',
            'start_day' => [5], 'is_active' => true, 'requires_document' => true,
            'reference_id' => $referenceId, 'splits_by_branch' => false,
        ]);
    }

    private function client(?string $taxSystemCode): Client
    {
        $taxSystem = $taxSystemCode
            ? TaxSystem::firstOrCreate(['code' => $taxSystemCode], ['name' => $taxSystemCode, 'is_active' => true])
            : null;

        return Client::create([
            'name' => 'ООО Реестр ' . uniqid(),
            'inn'  => '0310120251' . str_pad((string) (++self::$innCounter), 4, '0', STR_PAD_LEFT),
            'responsible_employee_id' => $this->admin->id,
            'accounting_method' => Client::ACCOUNTING_ACCRUAL,
            'tax_system_id' => $taxSystem?->id,
            'serves_accounting' => true, 'serves_tax' => true, 'serves_payroll' => true,
        ]);
    }

    private function item(Client $client, Service $service): EstimateItem
    {
        $estimate = Estimate::firstOrCreate(['client_id' => $client->id], ['total' => 0]);

        return $estimate->items()->firstOrCreate(['service_id' => $service->id], [
            'type' => 'recurring', 'name' => $service->name, 'periodicity' => 'Ежемесячно',
            'cost' => 0, 'quantity' => 1, 'total' => 0, 'sort_order' => 0,
        ]);
    }

    /** Ведомость за месяц [год, месяц] в задаче следующего месяца. */
    private function attachSheet(Client $client, string $file, array $accounts, array $month): void
    {
        $this->sheets[$file] = ['month' => $month, 'accounts' => $accounts];
        $this->attachLog($client, $this->osvService, $file, $this->nextMonth($month));
    }

    /** Реестр за месяц [год, месяц] в задаче следующего месяца. Число или готовый ответ читалки. */
    private function attachRegistry(Client $client, string $file, float|DocumentValue $sales, array $month): void
    {
        $this->registries[$file] = $sales instanceof DocumentValue
            ? $sales
            : DocumentValue::found($sales, [], DocumentPeriod::of(...$month));
        $this->attachLog($client, $this->esfService, $file, $this->nextMonth($month));
    }

    private function nextMonth(array $month): array
    {
        $next = \Carbon\CarbonImmutable::create($month[0], $month[1], 1)->addMonth();

        return [$next->year, $next->month];
    }

    private function attachLog(Client $client, Service $service, string $file, array $taskMonth): BuhTaskLog
    {
        $log = BuhTaskLog::create([
            'employee_id' => $this->admin->id, 'client_id' => $client->id,
            'estimate_item_id' => $this->item($client, $service)->id,
            'year' => $taskMonth[0], 'month' => $taskMonth[1], 'status' => 'completed',
        ]);

        $path = "buh_task_documents/{$log->id}/{$file}";
        Storage::disk('local')->put($path, 'x');
        $log->documents()->create(['path' => $path, 'name' => $file]);

        return $log;
    }
}
