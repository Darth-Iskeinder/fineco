<?php

namespace Tests\Feature;

use App\Models\BuhAdhocTask;
use App\Models\BuhTaskLog;
use App\Models\Client;
use App\Models\Employee;
use App\Models\Estimate;
use App\Models\Module;
use App\Models\Periodicity;
use App\Models\Role;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\WorkClockSegment;
use App\Services\WorkPhoto\DayPhoto;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * «Фото рабочего дня», этап 2а: кто видит страницу и как считается день.
 *
 * Сегодня 01.12.2026, 16:00 по Бишкеку (10:00 UTC). Смотрим в основном 30.11.
 */
class WorkPhotoPageTest extends TestCase
{
    use DatabaseTransactions;

    private Tenant $tenant;
    private Employee $admin;
    private Employee $accountant;
    private Client $client;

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

        Carbon::setTestNow('2026-12-01 10:00:00');

        Periodicity::firstOrCreate(['name' => 'Ежемесячно'], ['kind' => 'monthly']);

        $this->tenant = Tenant::create([
            'name'   => 'Фирма фото ' . uniqid(),
            'slug'   => 'work-photo-' . uniqid(),
            'status' => Tenant::STATUS_ACTIVE,
        ]);
        TenantContext::set($this->tenant);

        $this->admin      = $this->employee(Role::ADMIN);
        $this->accountant = $this->employee(Role::ACCOUNTANT);

        $module = Module::firstOrCreate(['name' => 'buhtasks'], ['display_name' => 'БухЗадачник', 'is_active' => true]);
        $this->accountant->modules()->attach($module->id);

        $this->client = Client::create([
            'name' => 'ООО Фото ' . uniqid(), 'inn' => 'PHOTO' . substr(uniqid(), -7),
            'responsible_employee_id' => $this->accountant->id,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // ── Доступ ────────────────────────────────────────────────────────────

    public function test_staff_do_not_see_it_without_the_flag(): void
    {
        // Пункт меню смотрим на странице Микромира: она открыта бухгалтеру своим флагом
        $this->tenant->setMicroworldEnabled(true);

        $this->actingAs($this->accountant, 'employee')->get(route('work-photo.index'))->assertNotFound();
        $this->actingAs($this->accountant, 'employee')->get(route('microworld.index'))
            ->assertOk()->assertDontSee('Фото рабочего дня');

        $this->tenant->setWorkPhotoEnabled(true);
        $this->actingAs($this->accountant->fresh(), 'employee')->get(route('microworld.index'))
            ->assertOk()->assertSee('Фото рабочего дня');
    }

    public function test_vendor_sees_it_and_picks_whose_day(): void
    {
        $this->asVendor()
            ->get(route('work-photo.index', ['employee' => $this->accountant->id, 'date' => '2026-11-30']))
            ->assertOk()
            ->assertSee('Фото рабочего дня')
            ->assertSee($this->accountant->full_name . ' · 30 ноября, понедельник');
    }

    public function test_flag_opens_it_to_staff_and_ignores_employee_param(): void
    {
        $this->tenant->setWorkPhotoEnabled(true);

        $this->actingAs($this->accountant, 'employee')
            ->get(route('work-photo.index', ['employee' => $this->admin->id]))
            ->assertOk()
            ->assertSee($this->accountant->full_name . ' · 1 декабря, вторник');
    }

    public function test_flag_needs_buhtasks_access(): void
    {
        $this->tenant->setWorkPhotoEnabled(true);

        $outsider = $this->employee(Role::ACCOUNTANT);
        $this->actingAs($outsider, 'employee')->get(route('work-photo.index'))->assertNotFound();
    }

    public function test_access_command_shows_and_switches(): void
    {
        $this->artisan('work-photo:access', ['--tenant' => $this->tenant->id])
            ->expectsOutputToContain('закрыто')->assertSuccessful();

        $this->artisan('work-photo:access', ['--tenant' => $this->tenant->id, '--on' => true])
            ->expectsOutputToContain('открыто')->assertSuccessful();

        $this->assertTrue($this->tenant->fresh()->workPhotoEnabled());
    }

    // ── Счёт дня ──────────────────────────────────────────────────────────

    public function test_day_totals_leave_out_system_stopped_timer(): void
    {
        $a = $this->planned('Банковские выписки');
        $b = $this->adhoc('Справка для банка');
        $c = $this->planned('Зарплата');

        // По Бишкеку: 09:00-10:00, 11:00-11:30, 12:00-12:10, и забытый с 14:00 до 20:00
        $this->segment($a, '2026-11-30 03:00:00', '2026-11-30 04:00:00', 'paused');
        $this->segment($b, '2026-11-30 05:00:00', '2026-11-30 05:30:00', 'completed');
        $this->segment($a, '2026-11-30 06:00:00', '2026-11-30 06:10:00', 'completed');
        $this->segment($c, '2026-11-30 08:00:00', '2026-11-30 14:00:00', WorkClockSegment::END_AUTO_STOP);

        $photo = $this->photo('2026-11-30');

        $this->assertSame(6000, $photo['recorded']);
        $this->assertSame('09:00', $photo['first']->format('H:i'));
        $this->assertSame('14:00', $photo['last']->format('H:i'), 'у забытого таймера в рамку идёт только начало');
        $this->assertSame(5 * 3600 - 6000, $photo['unrecorded']);
        $this->assertSame(6 * 3600, $photo['stopped']);
        $this->assertSame(1, $photo['stoppedCount']);

        $rows = collect($photo['rows'])->keyBy(fn ($r) => $r['task']['name']);
        $this->assertSame(4200, $rows['Банковские выписки']['seconds']);
        $this->assertSame(2, $rows['Банковские выписки']['visits']);
        $this->assertSame($this->client->name, $rows['Справка для банка']['task']['client']);
        $this->assertSame(0, $rows['Зарплата']['seconds']);
        $this->assertSame(6 * 3600, $rows['Зарплата']['stopped']);
        $this->assertSame('Банковские выписки', $photo['rows'][0]['task']['name'], 'сверху то, на что ушло больше времени');

        $this->asVendor()
            ->get(route('work-photo.index', ['employee' => $this->accountant->id, 'date' => '2026-11-30']))
            ->assertOk()
            ->assertSee('1 ч 40 мин')
            ->assertSee('с 09:00 до 14:00')
            ->assertSee('остановила система');
    }

    public function test_segment_over_midnight_is_split_between_days(): void
    {
        $a = $this->planned('Отчёт');

        // 23:30 29.11 до 00:30 30.11 по Бишкеку
        $this->segment($a, '2026-11-29 17:30:00', '2026-11-29 18:30:00', 'paused');

        $this->assertSame(1800, $this->photo('2026-11-29')['recorded']);
        $this->assertSame(1800, $this->photo('2026-11-30')['recorded']);
        $this->assertSame('00:00', $this->photo('2026-11-30')['first']->format('H:i'));
    }

    public function test_reset_time_still_counts(): void
    {
        $a = $this->planned('Возвращённая');
        $this->segment($a, '2026-11-30 03:00:00', '2026-11-30 03:20:00', 'review', ['reset_at' => '2026-11-30 07:00:00']);

        $this->assertSame(1200, $this->photo('2026-11-30')['recorded']);
    }

    public function test_running_timer_counts_up_to_now(): void
    {
        $a = $this->planned('Идёт сейчас');
        $this->segment($a, '2026-12-01 03:00:00', '2026-12-01 03:30:00', 'paused');
        $a->forceFill(['status' => 'running', 'resumed_at' => '2026-12-01 09:00:00'])->saveQuietly();

        $photo = $this->photo('2026-12-01');

        $this->assertTrue($photo['running']);
        $this->assertSame(1800 + 3600, $photo['recorded']);
        $this->assertSame(2, $photo['rows'][0]['visits']);
        $this->assertTrue($photo['rows'][0]['running']);

        // Вчерашний день идущий таймер не трогает
        $this->assertFalse($this->photo('2026-11-30')['running']);
    }

    public function test_other_peoples_segments_are_not_shown(): void
    {
        $other = $this->employee(Role::ACCOUNTANT);
        $a     = $this->planned('Чужая');
        $this->segment($a, '2026-11-30 03:00:00', '2026-11-30 04:00:00', 'paused', ['employee_id' => $other->id]);

        $this->assertSame([], $this->photo('2026-11-30')['rows']);
    }

    public function test_query_count_does_not_grow_with_segments(): void
    {
        for ($i = 0; $i < 40; $i++) {
            $task  = $i % 2 ? $this->planned('План ' . $i) : $this->adhoc('Вне ' . $i);
            $start = CarbonImmutable::parse('2026-12-01 02:00:00')->addMinutes($i * 5);
            $this->segment($task, $start, $start->addMinutes(3), 'completed');
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $photo = $this->photo('2026-12-01');
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertCount(40, $photo['rows']);
        $this->assertLessThanOrEqual(3, $queries, 'отрезки, плановые и внеплановые задачи, по одному запросу');
    }

    public function test_bad_or_future_date_falls_back_to_today(): void
    {
        foreach (['2026-12-05', '2026-11-01', '2026-02-31', 'вчера'] as $date) {
            $this->asVendor()
                ->get(route('work-photo.index', ['employee' => $this->accountant->id, 'date' => $date]))
                ->assertOk()
                ->assertSee('1 декабря, вторник');
        }
    }

    public function test_dead_admin_menu_item_is_gone(): void
    {
        $this->assertStringNotContainsString(
            'work-photos',
            file_get_contents(app_path('Providers/Filament/AdminPanelProvider.php')),
        );
    }


    // ── Помощники ─────────────────────────────────────────────────────────

    private function photo(string $day): array
    {
        return (new DayPhoto(CarbonImmutable::now()))
            ->build($this->accountant, CarbonImmutable::parse($day, DayPhoto::TIMEZONE));
    }

    private function asVendor()
    {
        return $this->actingAs($this->admin, 'employee')->withSession([
            'vendor.tenant_id'   => $this->tenant->id,
            'vendor.tenant_name' => $this->tenant->name,
            'vendor.last_seen'   => now()->timestamp,
        ]);
    }

    private function segment(BuhTaskLog|BuhAdhocTask $task, $start, $end, string $reason, array $extra = []): void
    {
        $start = CarbonImmutable::parse($start, 'UTC');
        $end   = CarbonImmutable::parse($end, 'UTC');

        (new WorkClockSegment())->forceFill(array_merge([
            'employee_id' => $this->accountant->id,
            'task_type'   => $task instanceof BuhTaskLog ? WorkClockSegment::TYPE_PLANNED : WorkClockSegment::TYPE_ADHOC,
            'task_id'     => $task->id,
            'client_id'   => $task->client_id,
            'started_at'  => $start,
            'ended_at'    => $end,
            'seconds'     => $end->getTimestamp() - $start->getTimestamp(),
            'end_reason'  => $reason,
        ], $extra))->save();
    }

    private function planned(string $name): BuhTaskLog
    {
        $service = Service::create([
            'name' => $name . ' ' . uniqid(), 'periodicity' => 'Ежемесячно',
            'start_day' => [5], 'is_active' => true,
        ]);
        $estimate = Estimate::firstOrCreate(['client_id' => $this->client->id], ['total' => 0]);
        $item = $estimate->items()->create([
            'service_id' => $service->id, 'type' => 'recurring', 'name' => $name,
            'periodicity' => 'Ежемесячно', 'cost' => 0, 'quantity' => 1, 'total' => 0, 'sort_order' => 0,
        ]);

        return BuhTaskLog::create([
            'employee_id' => $this->accountant->id, 'client_id' => $this->client->id, 'estimate_item_id' => $item->id,
            'year' => 2026, 'month' => 11, 'status' => 'paused', 'paused_seconds' => 0,
        ]);
    }

    private function adhoc(string $name): BuhAdhocTask
    {
        return BuhAdhocTask::create([
            'employee_id' => $this->accountant->id, 'created_by' => $this->accountant->id,
            'client_id' => $this->client->id, 'name' => $name, 'cost' => 0,
            'year' => 2026, 'month' => 11, 'status' => 'paused', 'paused_seconds' => 0,
        ]);
    }

    private function employee(string $role): Employee
    {
        return Employee::create([
            'full_name' => 'Сотрудник ' . $role . ' ' . uniqid(), 'position' => $role,
            'email' => 'photo.' . $role . '.' . uniqid() . '@example.com', 'password' => 'secret123',
            'role_id' => Role::where('name', $role)->value('id'),
            'status' => Employee::STATUS_ACTIVE,
        ]);
    }
}
