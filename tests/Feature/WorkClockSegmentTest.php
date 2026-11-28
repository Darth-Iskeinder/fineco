<?php

namespace Tests\Feature;

use App\Models\BuhAdhocTask;
use App\Models\BuhTaskLog;
use App\Models\Client;
use App\Models\Employee;
use App\Models\Estimate;
use App\Models\EstimateItem;
use App\Models\Module;
use App\Models\Periodicity;
use App\Models\Role;
use App\Models\Service;
use App\Models\WorkClockSegment;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * Отрезки таймера для «Фото рабочего дня» (этап 1, 28.11.2026). Кнопки таймера не знают
 * про отрезки: их пишет сохранение задачи. Здесь проверяем, что каждое «Старт → стоп»
 * оставляет ровно один отрезок с правильными границами и причиной, а сбой записи
 * не мешает таймеру.
 */
class WorkClockSegmentTest extends TestCase
{
    use DatabaseTransactions;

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
        \Illuminate\Support\Facades\DB::purge('mysql');

        return parent::setUpTraits();
    }

    protected function setUp(): void
    {
        parent::setUp();

        Periodicity::firstOrCreate(['name' => 'Ежемесячно'], ['kind' => 'monthly']);
        $role = Role::firstOrCreate(['name' => Role::ACCOUNTANT], ['display_name' => 'Бухгалтер']);
        $module = Module::firstOrCreate(
            ['name' => 'buhtasks'],
            ['display_name' => 'БухЗадачник', 'is_active' => true],
        );

        $this->accountant = Employee::create([
            'full_name' => 'Тест отрезки', 'position' => 'Бухгалтер',
            'email' => 'seg_' . uniqid() . '@test.kg', 'password' => bcrypt('x'),
            'role_id' => $role->id, 'status' => Employee::STATUS_ACTIVE,
        ]);
        $this->accountant->modules()->attach($module->id);

        $this->client = Client::create([
            'name' => 'ТОО Отрезки Тест', 'inn' => 'SEGMENT00000',
            'responsible_employee_id' => $this->accountant->id,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function log(): BuhTaskLog
    {
        $service = Service::create([
            'name' => 'Тест услуга ' . uniqid(), 'periodicity' => 'Ежемесячно',
            'start_day' => [5], 'is_active' => true,
        ]);
        $estimate = Estimate::firstOrCreate(['client_id' => $this->client->id], ['total' => 0]);
        $item = $estimate->items()->create([
            'service_id' => $service->id, 'type' => 'recurring',
            'name' => $service->name, 'periodicity' => 'Ежемесячно',
            'cost' => 0, 'quantity' => 1, 'total' => 0, 'sort_order' => 0,
        ]);

        return BuhTaskLog::create([
            'employee_id' => $this->accountant->id,
            'client_id' => $this->client->id,
            'estimate_item_id' => $item->id,
            'year' => now()->year, 'month' => now()->month,
            'status' => 'pending', 'paused_seconds' => 0,
        ]);
    }

    private function adhoc(): BuhAdhocTask
    {
        return BuhAdhocTask::create([
            'employee_id' => $this->accountant->id, 'created_by' => $this->accountant->id,
            'client_id' => $this->client->id,
            'name' => 'Внеплановая ' . uniqid(), 'cost' => 0,
            'year' => now()->year, 'month' => now()->month,
            'status' => 'pending', 'paused_seconds' => 0,
        ]);
    }

    private function hit(string $route, $task)
    {
        return $this->actingAs($this->accountant, 'employee')->postJson(route($route, $task))->assertOk();
    }

    private function segments(string $type, int $id)
    {
        return WorkClockSegment::where('task_type', $type)->where('task_id', $id)->orderBy('started_at')->get();
    }

    public function test_start_and_pause_leave_one_segment(): void
    {
        $log = $this->log();

        Carbon::setTestNow('2026-11-30 04:00:00'); // 10:00 по Бишкеку
        $this->hit('buhtasks.logs.start', $log);
        Carbon::setTestNow('2026-11-30 04:07:00');
        $this->hit('buhtasks.logs.pause', $log);

        $segments = $this->segments(WorkClockSegment::TYPE_PLANNED, $log->id);
        $this->assertCount(1, $segments);

        $s = $segments->first();
        $this->assertSame(420, $s->seconds);
        $this->assertSame('2026-11-30 04:00:00', $s->started_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-30 04:07:00', $s->ended_at->format('Y-m-d H:i:s'));
        $this->assertSame('paused', $s->end_reason);
        $this->assertSame($this->accountant->id, (int) $s->employee_id);
        $this->assertSame($this->client->id, (int) $s->client_id);
        $this->assertSame((int) $log->fresh()->tenant_id, (int) $s->tenant_id);
        $this->assertNull($s->reset_at);
    }

    /** Несколько запусков: отрезок на каждый, сумма равна времени задачи. */
    public function test_segments_sum_to_task_time(): void
    {
        $log = $this->log();

        Carbon::setTestNow('2026-11-30 04:00:00');
        $this->hit('buhtasks.logs.start', $log);
        Carbon::setTestNow('2026-11-30 04:30:00');
        $this->hit('buhtasks.logs.pause', $log);
        Carbon::setTestNow('2026-11-30 05:00:00');
        $this->hit('buhtasks.logs.start', $log);
        Carbon::setTestNow('2026-11-30 05:15:00');
        $this->hit('buhtasks.logs.complete', $log);

        $segments = $this->segments(WorkClockSegment::TYPE_PLANNED, $log->id);
        $this->assertSame([1800, 900], $segments->pluck('seconds')->all());
        $this->assertSame((int) $log->fresh()->paused_seconds, $segments->sum('seconds'));
        $this->assertContains($segments->last()->end_reason, ['completed', 'review']);

        $this->artisan('buhtasks:check-clock-segments', ['--tenant' => $this->accountant->tenant_id])->assertSuccessful();
    }

    /** Запуск другой задачи ставит прежнюю на паузу: её отрезок закрывается в ту же секунду. */
    public function test_switching_tasks_closes_previous_segment(): void
    {
        $planned = $this->log();
        $adhoc   = $this->adhoc();

        Carbon::setTestNow('2026-11-30 04:00:00');
        $this->hit('buhtasks.logs.start', $planned);
        Carbon::setTestNow('2026-11-30 04:20:00');
        $this->hit('buhtasks.adhoc.start', $adhoc);
        Carbon::setTestNow('2026-11-30 04:25:00');
        $this->hit('buhtasks.adhoc.pause', $adhoc);

        $p = $this->segments(WorkClockSegment::TYPE_PLANNED, $planned->id);
        $a = $this->segments(WorkClockSegment::TYPE_ADHOC, $adhoc->id);
        $this->assertSame([1200], $p->pluck('seconds')->all());
        $this->assertSame([300], $a->pluck('seconds')->all());
        $this->assertSame('2026-11-30 04:20:00', $a->first()->started_at->format('Y-m-d H:i:s'));
    }

    /** Забытый таймер: отрезок до 20:00 по Бишкеку и с пометкой, что остановила система. */
    public function test_forgotten_timer_segment_is_marked_auto_stop(): void
    {
        $log = $this->log();

        Carbon::setTestNow('2026-11-30 12:00:00'); // 18:00 по Бишкеку
        $this->hit('buhtasks.logs.start', $log);

        Carbon::setTestNow('2026-11-30 14:05:00');
        $this->artisan('buhtasks:stop-forgotten-timers', ['--tenant' => $this->accountant->tenant_id, '--apply' => true])->assertSuccessful();

        $s = $this->segments(WorkClockSegment::TYPE_PLANNED, $log->id)->sole();
        $this->assertSame(WorkClockSegment::END_AUTO_STOP, $s->end_reason);
        $this->assertSame(7200, $s->seconds);
        $this->assertSame('2026-11-30 14:00:00', $s->ended_at->format('Y-m-d H:i:s'));

        // Пометка не прилипает: следующую паузу человек ставит сам.
        Carbon::setTestNow('2026-12-01 04:00:00');
        $this->hit('buhtasks.logs.start', $log);
        Carbon::setTestNow('2026-12-01 04:10:00');
        $this->hit('buhtasks.logs.pause', $log);
        $this->assertSame('paused', $this->segments(WorkClockSegment::TYPE_PLANNED, $log->id)->last()->end_reason);
    }

    /** «Сбросить» обнуляет время задачи, но отрезки остаются: работа была. Помечаются. */
    public function test_reset_marks_segments_instead_of_deleting(): void
    {
        $log = $this->log();

        Carbon::setTestNow('2026-11-30 04:00:00');
        $this->hit('buhtasks.logs.start', $log);
        Carbon::setTestNow('2026-11-30 04:10:00');
        $this->hit('buhtasks.logs.pause', $log);
        $this->hit('buhtasks.logs.reset', $log);

        $s = $this->segments(WorkClockSegment::TYPE_PLANNED, $log->id)->sole();
        $this->assertNotNull($s->reset_at);
        $this->assertSame(0, (int) $log->fresh()->paused_seconds);

        $this->artisan('buhtasks:check-clock-segments', ['--tenant' => $this->accountant->tenant_id])->assertSuccessful();
    }

    /** Двойной «Старт» и пауза без запуска не оставляют пустых отрезков. */
    public function test_no_segment_without_counted_time(): void
    {
        $log = $this->log();

        Carbon::setTestNow('2026-11-30 04:00:00');
        $this->hit('buhtasks.logs.start', $log);
        $this->hit('buhtasks.logs.start', $log);
        $this->hit('buhtasks.logs.pause', $log); // та же секунда: 0 с

        $this->assertCount(0, $this->segments(WorkClockSegment::TYPE_PLANNED, $log->id));
    }

    /** Выключатель в конфиге: таймер работает, отрезки не пишутся. */
    public function test_switch_off_stops_recording(): void
    {
        config(['app.work_clock_segments' => false]);
        $log = $this->log();

        Carbon::setTestNow('2026-11-30 04:00:00');
        $this->hit('buhtasks.logs.start', $log);
        Carbon::setTestNow('2026-11-30 04:07:00');
        $this->hit('buhtasks.logs.pause', $log);

        $this->assertSame(420, $log->fresh()->paused_seconds);
        $this->assertCount(0, $this->segments(WorkClockSegment::TYPE_PLANNED, $log->id));
    }

    /** Запись отрезка упала: пауза всё равно проходит и время задачи засчитано. */
    public function test_failed_segment_write_does_not_break_timer(): void
    {
        Event::listen('eloquent.creating: ' . WorkClockSegment::class, function () {
            throw new \RuntimeException('отрезок не записался');
        });
        $log = $this->log();

        Carbon::setTestNow('2026-11-30 04:00:00');
        $this->hit('buhtasks.logs.start', $log);
        Carbon::setTestNow('2026-11-30 04:07:00');
        $this->hit('buhtasks.logs.pause', $log)->assertJsonPath('success', true);

        $log->refresh();
        $this->assertSame('paused', $log->status);
        $this->assertSame(420, $log->paused_seconds);
    }
}
