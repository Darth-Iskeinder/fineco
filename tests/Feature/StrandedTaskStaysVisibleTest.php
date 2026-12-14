<?php

namespace Tests\Feature;

use App\Models\BuhTaskLog;
use App\Models\Client;
use App\Models\ClientServiceSchedule;
use App\Models\Employee;
use App\Models\Estimate;
use App\Models\EstimateItem;
use App\Models\Module;
use App\Models\Periodicity;
use App\Models\Role;
use App\Models\Service;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Начатая задача не пропадает из БухЗадачника, когда у неё исчез срок в расписании.
 *
 * Сан Планет Органик (14.12.2026): июльские стат-отчёты начали и поставили на паузу, через
 * неделю клиенту перевели их на «По запросу». Срока не стало, задачи пропали с экрана, а
 * «Закрытие месяца» держало июнь красным: закрыть их было негде.
 */
class StrandedTaskStaysVisibleTest extends TestCase
{
    use DatabaseTransactions;

    private Employee $employee;
    private Client $client;
    private Service $service;
    private EstimateItem $item;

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

        Carbon::setTestNow('2026-12-14 12:00:00');

        Periodicity::firstOrCreate(['name' => 'Ежемесячно'], ['kind' => 'monthly']);
        Periodicity::firstOrCreate(['name' => 'По запросу'], ['kind' => 'on_request']);
        Module::firstOrCreate(['name' => 'buhtasks'], ['display_name' => 'БухЗадачник', 'is_active' => true]);

        $role = Role::firstOrCreate(['name' => Role::ACCOUNTANT], ['display_name' => 'Бухгалтер']);
        $this->employee = Employee::create([
            'full_name' => 'Тест Бухгалтер', 'position' => 'Бухгалтер',
            'email' => 'stranded_' . uniqid() . '@test.kg', 'password' => bcrypt('x'),
            'role_id' => $role->id, 'status' => Employee::STATUS_ACTIVE,
        ]);
        $this->employee->modules()->attach(Module::where('name', 'buhtasks')->pluck('id'));

        $this->service = Service::create([
            'name' => 'Стат-отчёт ' . uniqid(), 'periodicity' => 'Ежемесячно',
            'start_day' => [5], 'is_active' => true,
        ]);

        $this->client = Client::create([
            'name' => 'ООО Брошенная ' . uniqid(),
            'inn' => (string) random_int(10000000000000, 29999999999999),
            'responsible_employee_id' => $this->employee->id,
            'service_start_date' => '2026-01-01',
        ]);

        $estimate = Estimate::create(['client_id' => $this->client->id, 'total' => 0]);
        $estimate->forceFill(['created_at' => '2026-01-01 00:00:00'])->save();
        $this->item = $estimate->items()->create([
            'service_id' => $this->service->id, 'type' => 'recurring',
            'name' => $this->service->name, 'periodicity' => 'Ежемесячно',
            'cost' => 0, 'quantity' => 1, 'total' => 0, 'sort_order' => 0,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_paused_task_stays_after_switch_to_on_request(): void
    {
        $paused = $this->log(10, 'paused');
        $this->onRequest();

        $rows = $this->rows();

        $this->assertSame([$paused->id], $rows->pluck('log_id')->all(), 'Начатая задача пропала с экрана');
        $this->assertSame('paused', $rows->first()['status']);
        $this->assertSame([2026, 10], [$rows->first()['year'], $rows->first()['month']]);
    }

    /** Закрытая работа и не начатые месяцы не возвращаются: «По запросу» сам задач не даёт. */
    public function test_finished_and_untouched_months_stay_hidden(): void
    {
        $this->log(9, 'completed', ['completed_at' => '2026-09-10 10:00:00']);
        $this->onRequest();

        $this->assertTrue($this->rows()->isEmpty());
    }

    /** Если срок в расписании есть, строка одна, а не две. */
    public function test_scheduled_task_is_not_doubled(): void
    {
        $paused = $this->log(11, 'paused');

        $rows = $this->rows()->where('month', 11);

        $this->assertCount(1, $rows);
        $this->assertSame($paused->id, $rows->first()['log_id']);
    }

    /** Чужая начатая задача остаётся чужой: у меня её нет, у неё таймер другого человека. */
    public function test_someone_elses_paused_task_is_not_mine(): void
    {
        $other = Employee::create([
            'full_name' => 'Другой', 'position' => 'Бухгалтер',
            'email' => 'stranded_other_' . uniqid() . '@test.kg', 'password' => bcrypt('x'),
            'role_id' => $this->employee->role_id, 'status' => Employee::STATUS_ACTIVE,
        ]);
        $this->log(10, 'paused', ['employee_id' => $other->id]);
        $this->onRequest();

        $this->assertTrue($this->rows()->isEmpty());
    }

    /** Строку закрыли: начатая до закрытия задача видна, после него нет. */
    public function test_closed_item_keeps_paused_task_before_its_end(): void
    {
        $before = $this->log(10, 'paused');
        $this->log(12, 'paused');
        $this->item->update(['tasks_end_at' => '2026-10-31']);

        $this->assertSame([$before->id], $this->rows()->pluck('log_id')->filter()->values()->all());
    }

    private function onRequest(): void
    {
        ClientServiceSchedule::create([
            'client_id' => $this->client->id, 'service_id' => $this->service->id,
            'periodicity' => 'По запросу', 'start_month' => [], 'start_day' => [],
        ]);
    }

    private function log(int $month, string $status, array $extra = []): BuhTaskLog
    {
        return BuhTaskLog::create(array_merge([
            'employee_id' => $this->employee->id, 'client_id' => $this->client->id,
            'estimate_item_id' => $this->item->id, 'year' => 2026, 'month' => $month,
            'status' => $status, 'started_at' => "2026-{$month}-03 10:00:00",
        ], $extra));
    }

    private function rows()
    {
        return collect(
            $this->actingAs($this->employee, 'employee')
                ->get(route('buhtasks.index'))
                ->assertOk()
                ->viewData('tasks')
        )->where('client_id', $this->client->id)->values();
    }
}
