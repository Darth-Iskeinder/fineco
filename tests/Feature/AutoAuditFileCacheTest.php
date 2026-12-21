<?php

namespace Tests\Feature;

use App\Models\BuhTaskDocument;
use App\Models\Client;
use App\Models\Tenant;
use App\Services\AutoAudit\AutoAuditSources;
use App\Services\AutoAudit\BalanceSheetReader;
use App\Services\AutoAudit\DocumentPeriod;
use App\Services\AutoAudit\DocumentValue;
use App\Services\AutoAudit\FileReadCache;
use App\Services\AutoAudit\SingleTaxReportReader;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Запомненный разбор файлов (FileReadCache): файл, который уже разбирали, ночь не
 * разбирает заново, а ответ остаётся тем же до копейки.
 *
 * Читалки подменены счётчиками: так видно, разбирался файл или ответ взят из таблицы.
 * Ответ поддельной читалки зависит только от содержимого файла, как у настоящих.
 */
class AutoAuditFileCacheTest extends TestCase
{
    use DatabaseTransactions;

    private Tenant $tenant;

    /** Сколько раз читалки разбирали файл. */
    public int $parsed = 0;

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

        config(['app.auto_audit_file_cache' => true]);
        Storage::fake('local');
        $this->tenant = $this->makeTenant();
        TenantContext::set($this->tenant);

        $test = $this;

        // Содержимое файла «сумма;ГГГГ-ММ» или «битый».
        $this->app->instance(BalanceSheetReader::class, new class($test) extends BalanceSheetReader {
            public function __construct(private AutoAuditFileCacheTest $test) {}

            public function turnover(string $path, string $account, string $side = 'credit'): DocumentValue
            {
                $this->test->parsed++;
                $content = file_get_contents($path);

                if ($content === 'битый') {
                    return DocumentValue::unreadable('Файл не открылся как ведомость');
                }

                [$sum, $month] = explode(';', $content);
                $from = CarbonImmutable::parse("{$month}-01");

                return DocumentValue::found((float) $sum, ['счёт' => $account, 'строка' => 12, 'сумма' => (float) $sum], new DocumentPeriod(
                    $from,
                    $from->endOfMonth()->startOfDay(),
                    $from->addDays(27),
                ));
            }
        });

        // Отчёт по ЕН: «ИНН;сумма;ГГГГ-ММ».
        $this->app->instance(SingleTaxReportReader::class, new class($test) extends SingleTaxReportReader {
            public function __construct(private AutoAuditFileCacheTest $test) {}

            public function taxableBase(string $path): DocumentValue
            {
                $this->test->parsed++;
                [$inn, $sum, $month] = explode(';', file_get_contents($path));

                return DocumentValue::found((float) $sum, [], DocumentPeriod::of(...array_map('intval', explode('-', $month))), $inn);
            }
        });
    }

    protected function tearDown(): void
    {
        TenantContext::forget();

        parent::tearDown();
    }

    public function test_second_run_takes_the_file_from_the_table_with_the_same_answer(): void
    {
        $document = $this->document('osv-sept.xlsx', '13295746.49;2026-09');

        $first = $this->pass(fn (AutoAuditSources $s) => $s->read($this->client(), 'osv', '6110', $document));
        $second = $this->pass(fn (AutoAuditSources $s) => $s->read($this->client(), 'osv', '6110', $document));

        $this->assertSame(1, $this->parsed);
        $this->assertSame($first->toArray(), $second->toArray());
        $this->assertSame(13295746.49, $second->value);
        $this->assertSame('2026-09-28', $second->period->printedTo->toDateString());
    }

    public function test_replaced_file_is_parsed_again(): void
    {
        $document = $this->document('osv.xlsx', '100;2026-09');
        $this->pass(fn (AutoAuditSources $s) => $s->read($this->client(), 'osv', '6110', $document));

        Storage::disk('local')->put($document->path, '250;2026-09');
        $value = $this->pass(fn (AutoAuditSources $s) => $s->read($this->client(), 'osv', '6110', $document));

        $this->assertSame(2, $this->parsed);
        $this->assertSame(250.0, $value->value);
    }

    public function test_each_account_of_a_file_is_remembered_separately(): void
    {
        $document = $this->document('osv.xlsx', '100;2026-09');

        $this->pass(function (AutoAuditSources $s) use ($document) {
            $s->read($this->client(), 'osv', '6110', $document);
            $s->read($this->client(), 'osv', '3210', $document);
        });
        $value = $this->pass(fn (AutoAuditSources $s) => $s->read($this->client(), 'osv', '3210', $document));

        $this->assertSame(2, $this->parsed);
        $this->assertSame('3210', $value->trace['счёт']);
    }

    public function test_file_that_did_not_open_is_not_remembered(): void
    {
        $document = $this->document('osv.xlsx', 'битый');

        $this->pass(fn (AutoAuditSources $s) => $s->read($this->client(), 'osv', '6110', $document));
        $this->pass(fn (AutoAuditSources $s) => $s->read($this->client(), 'osv', '6110', $document));

        $this->assertSame(2, $this->parsed);
        $this->assertSame(0, DB::table(FileReadCache::TABLE)->where('tenant_id', $this->tenant->id)->count());
    }

    public function test_dry_run_reads_the_table_but_writes_nothing(): void
    {
        $document = $this->document('osv.xlsx', '100;2026-09');

        $this->pass(fn (AutoAuditSources $s) => $s->read($this->client(), 'osv', '6110', $document), persist: false);

        $this->assertSame(0, DB::table(FileReadCache::TABLE)->where('tenant_id', $this->tenant->id)->count());

        $this->pass(fn (AutoAuditSources $s) => $s->read($this->client(), 'osv', '6110', $document));
        $this->pass(fn (AutoAuditSources $s) => $s->read($this->client(), 'osv', '6110', $document), persist: false);

        $this->assertSame(2, $this->parsed);
    }

    public function test_another_firm_does_not_get_the_answer(): void
    {
        $document = $this->document('osv.xlsx', '100;2026-09');
        $this->pass(fn (AutoAuditSources $s) => $s->read($this->client(), 'osv', '6110', $document));

        TenantContext::set($this->makeTenant());
        $this->pass(fn (AutoAuditSources $s) => $s->read($this->client(), 'osv', '6110', $document));

        $this->assertSame(2, $this->parsed);
    }

    public function test_inn_is_still_checked_per_client(): void
    {
        $document = $this->document('en.pdf', '01234567891011;5000;2026-09');

        $own = $this->pass(fn (AutoAuditSources $s) => $s->read($this->client('01234567891011'), 'tax', 'base', $document));
        $other = $this->pass(fn (AutoAuditSources $s) => $s->read($this->client('02222222222222'), 'tax', 'base', $document));

        $this->assertSame(1, $this->parsed);
        $this->assertSame(DocumentValue::FOUND, $own->status);
        $this->assertSame(DocumentValue::WRONG_DOC, $other->status);
        $this->assertStringStartsWith(AutoAuditSources::INN_MISMATCH, $other->reason);
    }

    public function test_switched_off_cache_parses_every_time(): void
    {
        config(['app.auto_audit_file_cache' => false]);
        $document = $this->document('osv.xlsx', '100;2026-09');

        $this->pass(fn (AutoAuditSources $s) => $s->read($this->client(), 'osv', '6110', $document));
        $this->pass(fn (AutoAuditSources $s) => $s->read($this->client(), 'osv', '6110', $document));

        $this->assertSame(2, $this->parsed);
        $this->assertSame(0, DB::table(FileReadCache::TABLE)->where('tenant_id', $this->tenant->id)->count());
    }

    public function test_verify_mode_reports_same_absent_and_differing(): void
    {
        $same = $this->document('same.xlsx', '100;2026-09');
        $spoiled = $this->document('spoiled.xlsx', '200;2026-09');
        $fresh = $this->document('fresh.xlsx', '300;2026-09');

        $this->pass(function (AutoAuditSources $s) use ($same, $spoiled) {
            $s->read($this->client(), 'osv', '6110', $same);
            $s->read($this->client(), 'osv', '6110', $spoiled);
        });

        // Испорченная запись: в таблице сумма не та, что в файле.
        $row = DB::table(FileReadCache::TABLE)->where('tenant_id', $this->tenant->id)->where('result', 'like', '%200.0%')->first();
        DB::table(FileReadCache::TABLE)->where('id', $row->id)->update(['result' => str_replace('200.0', '201.0', $row->result)]);

        $sources = app(AutoAuditSources::class);
        $sources->reset(persist: false, verify: true);
        $this->parsed = 0;

        foreach ([$same, $spoiled, $fresh] as $document) {
            $sources->read($this->client(), 'osv', '6110', $document);
        }

        $verified = $sources->fileReads()->verified();

        $this->assertSame(3, $this->parsed);
        $this->assertSame(1, $verified['same']);
        $this->assertSame(1, $verified['absent']);
        $this->assertCount(1, $verified['differ']);
        $this->assertStringContainsString('spoiled.xlsx', $verified['differ'][0]['label']);
        $this->assertStringContainsString('201,00', $verified['differ'][0]['cached']);
        $this->assertStringContainsString('200,00', $verified['differ'][0]['fresh']);

        // Сверка ничего не пишет: свежий файл в таблицу не попал.
        $this->assertSame(2, DB::table(FileReadCache::TABLE)->where('tenant_id', $this->tenant->id)->count());
    }

    public function test_weekly_verification_stores_new_files_and_drops_wrong_records(): void
    {
        $spoiled = $this->document('spoiled.xlsx', '200;2026-09');
        $fresh = $this->document('fresh.xlsx', '300;2026-09');
        $this->pass(fn (AutoAuditSources $s) => $s->read($this->client(), 'osv', '6110', $spoiled));

        $row = DB::table(FileReadCache::TABLE)->where('tenant_id', $this->tenant->id)->first();
        DB::table(FileReadCache::TABLE)->where('id', $row->id)->update(['result' => str_replace('200.0', '201.0', $row->result)]);

        // Ночь на воскресенье: прогон записывающий, но с разбором заново.
        $sources = app(AutoAuditSources::class);
        $sources->reset(persist: true, verify: true);
        $value = $sources->read($this->client(), 'osv', '6110', $spoiled);
        $sources->read($this->client(), 'osv', '6110', $fresh);
        $sources->fileReads()->forgetDiffering();

        // Строка прогона посчитана по свежему разбору, а не по испорченной записи.
        $this->assertSame(200.0, $value->value);
        $this->assertCount(1, $sources->fileReads()->verified()['differ']);

        // Испорченная запись удалена, новый файл записан.
        $results = DB::table(FileReadCache::TABLE)->where('tenant_id', $this->tenant->id)->pluck('result')->all();
        $this->assertCount(1, $results);
        $this->assertStringContainsString('300.0', $results[0]);
    }

    public function test_same_name_and_size_with_other_content_is_a_different_file(): void
    {
        $first = $this->document('ОСВ сентябрь.xlsx', '100;2026-09');
        $second = $this->document('ОСВ сентябрь.xlsx', '101;2026-09');

        $this->pass(fn (AutoAuditSources $s) => $s->read($this->client(), 'osv', '6110', $first));
        $value = $this->pass(fn (AutoAuditSources $s) => $s->read($this->client(), 'osv', '6110', $second));

        $this->assertSame(2, $this->parsed);
        $this->assertSame(101.0, $value->value);
    }

    public function test_prune_removes_only_other_versions_of_this_firm(): void
    {
        $document = $this->document('osv.xlsx', '100;2026-09');
        $this->pass(fn (AutoAuditSources $s) => $s->read($this->client(), 'osv', '6110', $document));

        $other = $this->makeTenant();
        DB::table(FileReadCache::TABLE)->insert([
            ['tenant_id' => $this->tenant->id, 'read_key' => str_repeat('a', 64), 'version' => str_repeat('0', 64), 'result' => '{}', 'created_at' => now()],
            ['tenant_id' => $other->id, 'read_key' => str_repeat('a', 64), 'version' => str_repeat('0', 64), 'result' => '{}', 'created_at' => now()],
        ]);

        $sources = app(AutoAuditSources::class);
        $sources->reset();
        $sources->fileReads()->prune();

        $this->assertSame([FileReadCache::version()], DB::table(FileReadCache::TABLE)->where('tenant_id', $this->tenant->id)->pluck('version')->all());
        $this->assertSame(1, DB::table(FileReadCache::TABLE)->where('tenant_id', $other->id)->count());
    }

    public function test_value_survives_the_round_trip_unchanged(): void
    {
        $value = DocumentValue::uncertain('В ячейке не число', ['строка' => 7, 'сумма' => 0.1 + 0.2, 'части' => [1.0, 'два']], DocumentPeriod::of(2026, 3), '01234567891011');

        $json = json_encode($value->toArray(), JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE);

        $this->assertSame($value->toArray(), DocumentValue::fromArray(json_decode($json, true))->toArray());
    }

    /** Один прогон: reset, как в начале collect(), и чтение. */
    private function pass(callable $read, bool $persist = true): mixed
    {
        $sources = app(AutoAuditSources::class);
        $sources->reset($persist);

        return $read($sources);
    }

    private function document(string $name, string $content): BuhTaskDocument
    {
        static $id = 900000;
        $path = 'buh_task_documents/' . uniqid() . "-{$name}";
        Storage::disk('local')->put($path, $content);

        $document = new BuhTaskDocument(['name' => $name, 'path' => $path]);
        $document->id = ++$id;

        return $document;
    }

    private function client(string $inn = '01234567891011'): Client
    {
        return new Client(['name' => 'Клиент', 'inn' => $inn]);
    }

    private function makeTenant(): Tenant
    {
        return Tenant::create([
            'name'   => 'Фирма разбора ' . uniqid(),
            'slug'   => 'file-cache-' . uniqid(),
            'status' => Tenant::STATUS_ACTIVE,
        ]);
    }
}
