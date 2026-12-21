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
 * Проверка №13: выручка 6110 в ОСВ против продаж в реестре ЭСФ.
 *
 * Читалки подменены, как в AutoAuditRunTest: разбор самого реестра проверяет
 * EsfRegistryReaderTest. Здесь важно, кто попадает в проверку (режим УСН и ОСН), как
 * реестр встаёт в пару с ведомостью и что видит человек, когда реестр не сходится сам с собой.
 *
 * Проверка смотрит периоды с декабря 2026 (from), поэтому месяцы тут декабрь и 2027 год.
 */
class AutoAuditEsfTest extends TestCase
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
            public function __construct(private AutoAuditEsfTest $test) {}

            public function turnover(string $path, string $account, string $side = 'credit'): DocumentValue
            {
                return $this->test->fakeSheet(basename($path), $account);
            }
        });

        $this->app->instance(EsfRegistryReader::class, new class($test) extends EsfRegistryReader {
            public function __construct(private AutoAuditEsfTest $test) {}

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

    public function test_sales_match_revenue(): void
    {
        $client = $this->client('usn_en');
        $this->attachSheet($client, 'osv-dec.xlsx', ['6110' => 13295746.49], [2026, 12]);
        $this->attachRegistry($client, 'esf-dec.xlsx', 13295746.49, [2026, 12]);

        $row = $this->rule13($this->runAudit())->sole();

        $this->assertSame(AutoAuditResult::MATCHED, $row->outcome);
        $this->assertSame('13295746.49', $row->right_value);
    }

    public function test_sales_differ_from_revenue(): void
    {
        $client = $this->client('osno');
        $this->attachSheet($client, 'osv-dec.xlsx', ['6110' => 1500.00], [2026, 12]);
        $this->attachRegistry($client, 'esf-dec.xlsx', 1000.00, [2026, 12]);

        $row = $this->rule13($this->runAudit())->sole();

        $this->assertSame(AutoAuditResult::MISMATCH, $row->outcome);
        $this->assertSame('500.00', $row->difference);
        $this->assertSame(1, AutoAuditFinding::where('key', $row->key())->count());
    }

    public function test_only_usn_and_osn_clients_are_checked(): void
    {
        foreach (['psn', 'pvt', 'patent', 'sez', null] as $code) {
            $client = $this->client($code);
            $this->attachSheet($client, "osv-{$client->id}.xlsx", ['6110' => 1500.00], [2026, 12]);
            $this->attachRegistry($client, "esf-{$client->id}.xlsx", 1000.00, [2026, 12]);
        }

        $this->assertCount(0, $this->rule13($this->runAudit()));
    }

    public function test_firm_accounts_6110_and_6111_are_summed(): void
    {
        $this->tenant->setAutoAuditAccounts(13, ['6110', '6111'], 'test');

        $client = $this->client('usn_en');
        $this->attachSheet($client, 'osv-dec.xlsx', ['6110' => 700.00, '6111' => 300.00], [2026, 12]);
        $this->attachRegistry($client, 'esf-dec.xlsx', 1000.00, [2026, 12]);

        $row = $this->rule13($this->runAudit())->sole();

        $this->assertSame(AutoAuditResult::MATCHED, $row->outcome);
        $this->assertStringContainsString('6110: 700,00; 6111: 300,00', $row->reason);
    }

    public function test_months_before_the_check_appeared_are_skipped(): void
    {
        $client = $this->client('usn_en');
        $this->attachSheet($client, 'osv-nov.xlsx', ['6110' => 1500.00], [2026, 11]);
        $this->attachRegistry($client, 'esf-nov.xlsx', 1000.00, [2026, 11]);

        $this->assertCount(0, $this->rule13($this->runAudit()));
    }

    public function test_incomplete_registry_is_shown_with_its_reason_and_asked(): void
    {
        $client = $this->client('usn_en');
        $this->attachSheet($client, 'osv-dec.xlsx', ['6110' => 1000.00], [2026, 12]);
        $reason = 'Реестр ЭСФ неполный: в шапке «Количество операций» 4, а продаж с суммой и датой поставки 2 (строка 7 пустая или без даты)';
        $this->attachRegistry($client, 'esf-dec.xlsx', DocumentValue::wrongDocument($reason), [2026, 12]);

        $row = $this->runAudit()->firstWhere('outcome', AutoAuditResult::WRONG_DOCUMENT);

        $this->assertNotNull($row);
        $this->assertSame('13', $row->rule);
        $this->assertSame($reason, $row->reason);
        $this->assertSame(1, AutoAuditFinding::where('key', $row->key())->count());
    }

    public function test_empty_registry_takes_its_month_from_the_task(): void
    {
        $client = $this->client('usn_en');
        $this->attachSheet($client, 'osv-dec.xlsx', ['6110' => 500.00], [2026, 12]);
        // Продаж ноль: дат нет, периода читалка не знает. Задача январская, значит декабрь.
        $this->attachRegistry($client, 'esf-dec.xlsx', DocumentValue::found(0.0), [2026, 12]);

        $row = $this->rule13($this->runAudit())->sole();

        $this->assertSame(AutoAuditResult::MISMATCH, $row->outcome);
        $this->assertSame('2026-12-01', $row->period_from->toDateString());
        $this->assertSame('0.00', $row->right_value);
    }

    public function test_quarter_registry_is_compared_with_three_sheets(): void
    {
        $client = $this->client('usn_en');

        foreach ([1 => 100.00, 2 => 200.00, 3 => 300.00] as $month => $revenue) {
            $this->attachSheet($client, "osv-{$month}.xlsx", ['6110' => $revenue], [2027, $month]);
        }

        $quarter = new DocumentPeriod(\Carbon\CarbonImmutable::create(2027, 1, 1), \Carbon\CarbonImmutable::create(2027, 3, 31));
        $this->attachRegistry($client, 'esf-q1.xlsx', DocumentValue::found(600.00, [], $quarter), [2027, 3]);

        $row = $this->rule13($this->runAudit())->sole();

        $this->assertSame(AutoAuditResult::MATCHED, $row->outcome);
        $this->assertSame('600.00', $row->left_value);
    }

    public function test_balance_sheet_in_registry_task_is_named(): void
    {
        $client = $this->client('usn_en');
        $this->attachSheet($client, 'osv-dec.xlsx', ['6110' => 1000.00], [2026, 12]);
        // В задачу реестра по ошибке положили ведомость.
        $this->sheets['osv-copy.xlsx'] = ['month' => [2026, 12], 'accounts' => ['6110' => 1000.00]];
        $this->attachLog($client, $this->esfService, 'osv-copy.xlsx', [2027, 1]);

        $row = $this->runAudit()->firstWhere('outcome', AutoAuditResult::WRONG_DOCUMENT);

        $this->assertNotNull($row);
        $this->assertSame('Это оборотно-сальдовая ведомость за декабрь 2026, а не реестр ЭСФ', $row->reason);
    }

    // ---------------------------------------------------------------------------------

    private function runAudit(): Collection
    {
        app(AutoAuditRunner::class)->run();

        return AutoAuditResult::current()->orderBy('id')->get();
    }

    private function rule13(Collection $rows): Collection
    {
        return $rows->filter(fn (AutoAuditResult $row) => $row->rule === '13')->values();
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
