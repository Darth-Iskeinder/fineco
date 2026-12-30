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
use App\Services\AutoAudit\SingleTaxReportReader;
use App\Services\AutoAudit\VatReportReader;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Проверка №16: продажи без НДС в отчёте по НДС против реестра ЭСФ, без ведомости.
 *
 * Читалки подменены, как в AutoAuditEsfTest: разбор бланка проверяет VatReportReaderTest.
 * Здесь важно, кто попадает в проверку (ОСН, полное обслуживание или налоговый учёт), что
 * ведомость ей не нужна и что соседняя №13 идёт как шла.
 */
class AutoAuditVatTest extends TestCase
{
    use DatabaseTransactions;

    private Tenant $tenant;
    private Employee $admin;
    private Service $osvService;
    private Service $esfService;
    private Service $vatService;

    private static int $innCounter = 0;

    /** Имя файла => ['month' => [год, месяц], 'accounts' => [счёт => оборот]]. */
    private array $sheets = [];

    /** Имя файла => DocumentValue, который отдаст читалка реестра. */
    private array $registries = [];

    /** Имя файла реестра => сумма авансов в нём. */
    private array $advances = [];

    /** Имя файла => DocumentValue, который отдаст читалка отчёта по НДС. */
    private array $reports = [];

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
        $this->vatService = $this->service('Отчет НДС', AutoAuditRunner::REF_VAT_REPORT);

        $test = $this;

        $this->app->instance(BalanceSheetReader::class, new class($test) extends BalanceSheetReader {
            public function __construct(private AutoAuditVatTest $test) {}

            public function turnover(string $path, string $account, string $side = 'credit'): DocumentValue
            {
                return $this->test->fakeSheet(basename($path), $account);
            }
        });

        $this->app->instance(EsfRegistryReader::class, new class($test) extends EsfRegistryReader {
            public function __construct(private AutoAuditVatTest $test) {}

            public function sales(string $path): DocumentValue
            {
                return $this->test->fakeRegistry(basename($path));
            }

            public function salesWithAdvances(string $path): DocumentValue
            {
                return $this->test->fakeRegistryWithAdvances(basename($path));
            }
        });

        $this->app->instance(VatReportReader::class, new class($test) extends VatReportReader {
            public function __construct(private AutoAuditVatTest $test) {}

            public function sales(string $path): DocumentValue
            {
                return $this->test->fakeReport(basename($path));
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

    public function fakeRegistryWithAdvances(string $file): DocumentValue
    {
        $sales = $this->fakeRegistry($file);

        return isset($this->advances[$file])
            ? DocumentValue::found($sales->value + $this->advances[$file], [], $sales->period, null, [EsfRegistryReader::ADVANCES => $this->advances[$file]])
            : $sales;
    }

    public function fakeReport(string $file): DocumentValue
    {
        return $this->reports[$file] ?? DocumentValue::wrongDocument('Это не отчёт по НДС: не нашли строку отчётного периода');
    }

    public function test_report_matches_registry_without_balance_sheet(): void
    {
        $client = $this->client('osno');
        $this->attachReport($client, 'vat-dec.pdf', 13295746.49, [2026, 12]);
        $this->attachRegistry($client, 'esf-dec.xlsx', 13295746.49, [2026, 12]);

        $row = $this->runAudit()->sole();

        $this->assertSame('16', $row->rule);
        $this->assertSame(AutoAuditResult::MATCHED, $row->outcome);
        $this->assertSame(['vat', 'esf'], array_column($row->sources, 'side'));
    }

    public function test_difference_asks_the_accountant(): void
    {
        $client = $this->client('osno');
        $this->attachReport($client, 'vat-dec.pdf', 1500.00, [2026, 12]);
        $this->attachRegistry($client, 'esf-dec.xlsx', 1000.00, [2026, 12]);

        $row = $this->rule16($this->runAudit())->sole();

        $this->assertSame(AutoAuditResult::MISMATCH, $row->outcome);
        $this->assertSame(['1500.00', '1000.00', '500.00'], [$row->left_value, $row->right_value, $row->difference]);
        $this->assertSame('В отчёте по НДС', $row->leftTitle());
        $this->assertSame(1, AutoAuditFinding::where('key', $row->key())->count());
    }

    public function test_tax_only_client_is_checked_and_payroll_only_is_not(): void
    {
        foreach (['serves_tax' => 1, 'serves_payroll' => 0] as $column => $expected) {
            $client = $this->client('osno', [$column]);
            // Ведомость у него лежит, но №13 и №14 нужно полное обслуживание.
            $this->attachSheet($client, "osv-{$client->id}.xlsx", ['6110' => 5.00], [2026, 12]);
            $this->attachReport($client, "vat-{$client->id}.pdf", 1000.00, [2026, 12]);
            $this->attachRegistry($client, "esf-{$client->id}.xlsx", 1000.00, [2026, 12]);

            $rows = $this->runAudit()->where('client_id', $client->id);

            $this->assertSame($expected ? ['16'] : [], $rows->pluck('rule')->values()->all(), $column);
        }
    }

    public function test_only_osn_clients_are_checked(): void
    {
        foreach (['usn_en', 'pvt', null] as $code) {
            $client = $this->client($code);
            $this->attachReport($client, "vat-{$client->id}.pdf", 1500.00, [2026, 12]);
            $this->attachRegistry($client, "esf-{$client->id}.xlsx", 1000.00, [2026, 12]);
        }

        $this->assertCount(0, $this->rule16($this->runAudit()));
    }

    public function test_rule_13_goes_on_next_to_it(): void
    {
        $client = $this->client('osno');
        $this->attachSheet($client, 'osv-dec.xlsx', ['6110' => 900.00], [2026, 12]);
        $this->attachReport($client, 'vat-dec.pdf', 1000.00, [2026, 12]);
        $this->attachRegistry($client, 'esf-dec.xlsx', 1000.00, [2026, 12]);

        $rows = $this->runAudit()->keyBy('rule');

        $this->assertSame(AutoAuditResult::MISMATCH, $rows['13']->outcome);
        $this->assertSame(['osv', 'esf'], array_column($rows['13']->sources, 'side'));
        $this->assertSame(AutoAuditResult::MATCHED, $rows['16']->outcome);
    }

    public function test_quarterly_registry_is_compared_with_three_reports(): void
    {
        $client = $this->client('osno');

        foreach ([1 => 100.00, 2 => 200.00, 3 => 300.00] as $month => $sum) {
            $this->attachReport($client, "vat-{$month}.pdf", $sum, [2027, $month]);
        }

        $this->attachRegistry($client, 'esf-q1.xlsx', DocumentValue::found(600.00, [], $this->firstQuarter()), [2027, 3]);

        $row = $this->rule16($this->runAudit())->sole();

        $this->assertSame(AutoAuditResult::MATCHED, $row->outcome);
        $this->assertSame('600.00', $row->left_value);
    }

    public function test_quarter_without_one_report_names_the_month(): void
    {
        $client = $this->client('osno');
        $this->attachReport($client, 'vat-1.pdf', 100.00, [2027, 1]);
        $this->attachReport($client, 'vat-3.pdf', 300.00, [2027, 3]);
        $this->attachRegistry($client, 'esf-q1.xlsx', DocumentValue::found(600.00, [], $this->firstQuarter()), [2027, 3]);

        $row = $this->runAudit()->sole();

        $this->assertSame(AutoAuditResult::MISSING_DOCUMENT, $row->outcome);
        $this->assertSame('16', $row->rule);
        $this->assertSame('Нет отчёта по НДС за февраль 2027', $row->reason);
    }

    public function test_task_closed_without_the_report(): void
    {
        $client = $this->client('osno');
        $this->attachRegistry($client, 'esf-dec.xlsx', 1000.00, [2026, 12]);
        BuhTaskLog::create([
            'employee_id' => $this->admin->id, 'client_id' => $client->id,
            'estimate_item_id' => $this->item($client, $this->vatService)->id,
            'year' => 2027, 'month' => 1, 'status' => 'completed',
        ]);

        $row = $this->runAudit()->sole();

        $this->assertSame(AutoAuditResult::MISSING_DOCUMENT, $row->outcome);
        $this->assertSame('16', $row->rule);
    }

    public function test_report_of_another_company_is_caught_by_inn(): void
    {
        $client = $this->client('osno');
        $this->attachReport($client, 'vat-dec.pdf', DocumentValue::found(1000.00, [], DocumentPeriod::of(2026, 12), '01234567890123'), [2026, 12]);
        $this->attachRegistry($client, 'esf-dec.xlsx', 1000.00, [2026, 12]);

        $row = $this->runAudit()->sole();

        $this->assertSame(AutoAuditResult::WRONG_DOCUMENT, $row->outcome);
        $this->assertStringStartsWith('ИНН не совпадает', $row->reason);
    }

    /** Читалка ЕН узнаёт бланк НДС как свой (проверено на отчёте «Мета Ком»). */
    public function test_vat_report_is_never_called_a_single_tax_report(): void
    {
        $this->app->instance(SingleTaxReportReader::class, new class extends SingleTaxReportReader {
            public function __construct() {}

            public function taxableBase(string $path): DocumentValue
            {
                return DocumentValue::uncertain('колонку не нашли', [], DocumentPeriod::of(2026, 12));
            }
        });

        // Отчёт по НДС лежит в задаче реестра.
        $misplaced = $this->client('osno');
        $this->reports['vat-misplaced.pdf'] = DocumentValue::found(1000.00, [], DocumentPeriod::of(2026, 12));
        $this->attachLog($misplaced, $this->esfService, 'vat-misplaced.pdf', [2027, 1]);

        // Отчёт на своём месте, но не сходится сам с собой.
        $broken = $this->client('osno');
        $reason = VatReportReader::BROKEN . ': в Приложении 01 одно, на первой странице другое';
        $this->attachReport($broken, 'vat-broken.pdf', DocumentValue::wrongDocument($reason), [2026, 12]);

        $rows = $this->runAudit()->keyBy('client_id');

        $this->assertSame('Это отчёт по НДС за декабрь 2026, а не реестр ЭСФ', $rows[$misplaced->id]->reason);
        $this->assertSame($reason, $rows[$broken->id]->reason);
    }

    /** Сан Планет Органик, сентябрь 2026: аванс входит в отчёт по НДС, но не в выручку. */
    public function test_advances_count_here_and_do_not_count_in_rule_13(): void
    {
        $client = $this->client('osno');
        $this->advances['esf-dec.xlsx'] = 20380.37;
        $this->attachSheet($client, 'osv-dec.xlsx', ['6110' => 12471226.53], [2026, 12]);
        $this->attachRegistry($client, 'esf-dec.xlsx', 12471226.53, [2026, 12]);
        $this->attachReport($client, 'vat-dec.pdf', 12491606.90, [2026, 12]);

        $rows = $this->runAudit()->keyBy('rule');

        $this->assertSame(AutoAuditResult::MATCHED, $rows['16']->outcome);
        $this->assertStringContainsString('авансы на 20 380,37', $rows['16']->reason);
        $this->assertSame(AutoAuditResult::MATCHED, $rows['13']->outcome);
        $this->assertSame('12471226.53', $rows['13']->right_value);
    }

    /** Он же, август: снятые авансы (в реестре с минусом, читалка отдаёт плюсом) в отчёт не попали. */
    public function test_advances_missing_from_the_report_are_named(): void
    {
        $client = $this->client('osno');
        $this->advances['esf-dec.xlsx'] = 54613.11;
        $this->attachRegistry($client, 'esf-dec.xlsx', 221532.13, [2026, 12]);
        $this->attachReport($client, 'vat-dec.pdf', 221532.13, [2026, 12]);

        $row = $this->rule16($this->runAudit())->sole();

        $this->assertSame(AutoAuditResult::MISMATCH, $row->outcome);
        $this->assertSame('В отчёт по НДС не вошли авансы на 54 613,11, без них суммы сходятся', $row->reason);
    }

    /** Продаж нет, месяц взят по задаче: авансы при этом не теряются. */
    public function test_registry_with_only_advances(): void
    {
        $client = $this->client('osno');
        $this->advances['esf-dec.xlsx'] = 92105.27;
        $this->attachRegistry($client, 'esf-dec.xlsx', DocumentValue::found(0.0), [2026, 12]);
        $this->attachReport($client, 'vat-dec.pdf', 92105.27, [2026, 12]);

        $row = $this->rule16($this->runAudit())->sole();

        $this->assertSame(AutoAuditResult::MATCHED, $row->outcome);
        $this->assertStringContainsString('авансы на 92 105,27', $row->reason);
    }

    public function test_months_before_the_check_appeared_are_skipped(): void
    {
        $client = $this->client('osno');
        $this->attachReport($client, 'vat-oct.pdf', 1500.00, [2026, 10]);
        $this->attachRegistry($client, 'esf-oct.xlsx', 1000.00, [2026, 10]);

        $this->assertCount(0, $this->runAudit());
    }

    /** Ноябрь 2026 первый месяц для №13, №14 и №16. */
    public function test_november_is_the_first_checked_month(): void
    {
        $client = $this->client('osno');
        $this->attachSheet($client, 'osv-nov.xlsx', ['6110' => 1000.00], [2026, 11]);
        $this->attachReport($client, 'vat-nov.pdf', 1000.00, [2026, 11]);
        $this->attachRegistry($client, 'esf-nov.xlsx', 1000.00, [2026, 11]);

        $this->assertSame(['13', '16'], $this->runAudit()->pluck('rule')->reject('14')->sort()->values()->all());
    }

    /** БП «Отчет НДС» в фирме не помечен: №16 не идёт, остальное как было. */
    public function test_firm_without_marked_report_is_not_affected(): void
    {
        $this->vatService->update(['reference_id' => null]);

        $client = $this->client('osno');
        $this->attachSheet($client, 'osv-dec.xlsx', ['6110' => 1000.00], [2026, 12]);
        $this->attachRegistry($client, 'esf-dec.xlsx', 1000.00, [2026, 12]);

        $this->assertSame(['13'], $this->runAudit()->pluck('rule')->reject('14')->values()->all());
    }

    // ---------------------------------------------------------------------------------

    private function firstQuarter(): DocumentPeriod
    {
        return new DocumentPeriod(\Carbon\CarbonImmutable::create(2027, 1, 1), \Carbon\CarbonImmutable::create(2027, 3, 31));
    }

    /** Отчёт за месяц [год, месяц] в задаче следующего месяца, ИНН как в карточке. */
    private function attachReport(Client $client, string $file, float|DocumentValue $sales, array $month): void
    {
        $this->reports[$file] = $sales instanceof DocumentValue
            ? $sales
            : DocumentValue::found($sales, [], DocumentPeriod::of(...$month), $client->inn);
        $this->attachLog($client, $this->vatService, $file, $this->nextMonth($month));
    }

    private function runAudit(): Collection
    {
        app(AutoAuditRunner::class)->run();

        return AutoAuditResult::current()->orderBy('id')->get();
    }

    private function rule16(Collection $rows): Collection
    {
        return $rows->filter(fn (AutoAuditResult $row) => $row->rule === '16')->values();
    }

    private function service(string $name, int $referenceId): Service
    {
        return Service::create([
            'name' => $name . ' ' . uniqid(), 'periodicity' => 'Ежемесячно',
            'start_day' => [5], 'is_active' => true, 'requires_document' => true,
            'reference_id' => $referenceId, 'splits_by_branch' => false,
        ]);
    }

    /** @param string[] $serves колонки типов обслуживания, по умолчанию все три */
    private function client(?string $taxSystemCode, array $serves = ['serves_accounting', 'serves_tax', 'serves_payroll']): Client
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
            'serves_accounting' => in_array('serves_accounting', $serves), 'serves_tax' => in_array('serves_tax', $serves),
            'serves_payroll' => in_array('serves_payroll', $serves),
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
