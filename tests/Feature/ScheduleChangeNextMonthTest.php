<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ClientPastSchedule;
use App\Models\Employee;
use App\Models\Estimate;
use App\Models\Module;
use App\Models\Periodicity;
use App\Models\Role;
use App\Models\Service;
use App\Models\TaskReminder;
use App\Services\Dashboard\PlannedTaskWalk;
use App\Services\MonthClosing\MonthClosingBoard;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Смена срока БП у клиента работает со следующего месяца, прошлое не меняется (02.01.2027).
 *
 * Полезный туризм сдавал единый налог раз в квартал. 01.01.2027 срок сменили на
 * «Ежемесячно», и в просрочке появились август, сентябрь, ноябрь и декабрь.
 */
class ScheduleChangeNextMonthTest extends TestCase
{
    use DatabaseTransactions;

    private const QUARTERLY = ['periodicity' => 'Ежеквартально', 'start_month' => [1, 4, 7, 10], 'start_day' => [20]];
    private const MONTHLY   = ['periodicity' => 'Ежемесячно', 'start_month' => [], 'start_day' => [17]];

    private Employee $accountant;
    private Client $client;
    private Service $service;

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
        Carbon::setTestNow('2027-01-15 10:00:00');

        foreach (['Ежемесячно' => 'monthly', 'Ежеквартально' => 'quarterly', 'Еженедельно' => 'weekly', 'По запросу' => 'on_request'] as $name => $kind) {
            Periodicity::firstOrCreate(['name' => $name], ['kind' => $kind]);
        }

        $role    = Role::firstOrCreate(['name' => Role::ACCOUNTANT], ['display_name' => 'Бухгалтер']);
        $modules = collect(['buhtasks' => 'БухЗадачник', 'clients' => 'Клиенты'])
            ->map(fn ($label, $name) => Module::firstOrCreate(['name' => $name], ['display_name' => $label, 'is_active' => true])->id);

        $this->accountant = Employee::create([
            'full_name' => 'Тест Бухгалтер', 'position' => 'Бухгалтер',
            'email' => 'schedchange_' . uniqid() . '@test.kg', 'password' => bcrypt('x'),
            'role_id' => $role->id, 'status' => Employee::STATUS_ACTIVE,
        ]);
        $this->accountant->modules()->attach($modules->values()->all());

        $this->client = Client::create([
            'name' => 'ОсОО Переход ' . uniqid(), 'inn' => strtoupper(substr(md5(uniqid()), 0, 12)),
            'responsible_employee_id' => $this->accountant->id, 'service_start_date' => '2025-03-01',
        ]);
        Estimate::create(['client_id' => $this->client->id, 'total' => 0])
            ->forceFill(['created_at' => '2026-05-10'])->save();

        $this->service = Service::create(['name' => 'Единый налог ' . uniqid(), 'is_active' => true, 'cost' => 0] + self::QUARTERLY);
        $this->addItem($this->service);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function addItem(Service $service): void
    {
        $this->client->estimates()->first()->items()->create([
            'service_id' => $service->id, 'type' => 'recurring', 'name' => $service->name,
            'periodicity' => $service->periodicity, 'cost' => 0, 'quantity' => 1, 'total' => 0,
            'sort_order' => 0, 'assignee_id' => $this->accountant->id,
        ]);
    }

    /** Сохранить смету, как со страницы: строка остаётся, срок меняется. null = сброс. */
    private function change(?array $schedule): void
    {
        $this->actingAs($this->accountant, 'employee')
            ->postJson(route('clients.estimate.save', $this->client), [
                'tariff_bps' => [['service_id' => $this->service->id, 'enabled' => true, 'quantity' => 1]],
                'schedules'  => [['service_id' => $this->service->id, 'reset' => $schedule === null] + ($schedule ?? [])],
            ])->assertOk();
    }

    /** Сроки задач в БухЗадачнике. */
    private function screen(): array
    {
        $tasks = $this->actingAs($this->accountant, 'employee')
            ->get(route('buhtasks.index'))->assertOk()->viewData('tasks');

        return collect($tasks)->where('client_id', $this->client->id)->pluck('due_date')->sort()->values()->all();
    }

    /** То же по обходу страницы «Руководитель» и «Микромира», только до конца месяца. */
    private function walk(): array
    {
        $today = CarbonImmutable::now()->startOfDay();
        $dates = [];
        PlannedTaskWalk::load($today->subMonths(6), $today->endOfMonth(), 2026, $today, collect([$this->client->id]))
            ->each(function ($task) use (&$dates) { $dates[] = $task->due?->toDateString(); });
        sort($dates);

        return $dates;
    }

    private function pastCount(): int
    {
        return ClientPastSchedule::where('client_id', $this->client->id)->count();
    }

    public function test_quarter_to_month_adds_nothing_to_the_past(): void
    {
        $before = ['2026-07-20', '2026-10-20', '2027-01-20'];
        $this->assertSame($before, $this->screen());

        $this->change(self::MONTHLY);

        $this->assertSame($before, $this->screen(), 'в месяц смены всё по-старому');
        $this->assertSame($before, $this->walk());

        Carbon::setTestNow('2027-03-05 10:00:00');
        $after = ['2026-10-20', '2027-01-20', '2027-02-17', '2027-03-17'];
        $this->assertSame($after, $this->screen());
        $this->assertSame($after, $this->walk());
    }

    public function test_month_to_quarter_keeps_past_debt(): void
    {
        $this->service->fill(self::MONTHLY)->saveQuietly(); // начальный срок, не смена
        $this->change(self::QUARTERLY);

        Carbon::setTestNow('2027-04-02 10:00:00');
        $expected = ['2026-10-17', '2026-11-17', '2026-12-17', '2027-01-17', '2027-04-20'];
        $this->assertSame($expected, $this->screen());
        $this->assertSame($expected, $this->walk());
    }

    public function test_new_day_works_from_next_month(): void
    {
        $this->service->fill(self::MONTHLY)->saveQuietly(); // начальный срок, не смена
        $this->change(['start_day' => [25]] + self::MONTHLY);

        Carbon::setTestNow('2027-02-10 10:00:00');
        $this->assertSame(['2026-12-17', '2027-01-17', '2027-02-25'], array_slice($this->screen(), -3));
    }

    /** У недельных до смены слот это дата, после смены месяц: kind берётся у каждой даты свой. */
    public function test_week_to_month(): void
    {
        $this->service->fill(['periodicity' => 'Еженедельно', 'start_month' => null, 'start_day' => [1]])->saveQuietly();
        $this->change(self::MONTHLY);

        Carbon::setTestNow('2027-02-10 10:00:00');
        $expected = ['2027-01-04', '2027-01-11', '2027-01-18', '2027-01-25', '2027-02-17'];
        $this->assertSame($expected, array_slice($this->screen(), -5));
        $this->assertSame($expected, array_slice($this->walk(), -5));
    }

    public function test_on_request_stops_plan_from_next_month_only(): void
    {
        $this->change(['periodicity' => 'По запросу']);

        Carbon::setTestNow('2027-02-10 10:00:00');
        $this->assertSame(['2026-10-20', '2027-01-20'], $this->screen());
    }

    public function test_last_edit_of_the_month_wins_and_first_schedule_is_remembered(): void
    {
        $this->change(['start_day' => [5]] + self::MONTHLY);
        $this->change(self::MONTHLY);

        $this->assertSame(1, $this->pastCount());
        Carbon::setTestNow('2027-02-10 10:00:00');
        $this->assertSame(['2026-10-20', '2027-01-20', '2027-02-17'], $this->screen());
    }

    public function test_change_taken_back_leaves_no_trace(): void
    {
        $this->change(self::MONTHLY);
        $this->change(null);

        $this->assertSame(0, $this->pastCount());
        $this->assertSame(['2026-07-20', '2026-10-20', '2027-01-20'], $this->screen());
    }

    public function test_changes_in_different_months_keep_every_period(): void
    {
        $this->change(self::MONTHLY);
        Carbon::setTestNow('2027-02-10 10:00:00');
        $this->change(null); // обратно к каталогу, к кварталу

        Carbon::setTestNow('2027-04-10 10:00:00');
        $this->assertSame(['2026-10-20', '2027-01-20', '2027-02-17', '2027-04-20'], $this->screen());
    }

    public function test_same_schedule_saved_again_is_not_a_change(): void
    {
        $this->change(['start_month' => [10, 7, 4, 1]] + self::QUARTERLY);

        $this->assertSame(0, $this->pastCount());
    }

    /** БП ещё не было в смете: прошлого у него нет, запоминать нечего. */
    public function test_new_service_remembers_nothing(): void
    {
        $this->client->estimates()->first()->items()->delete();
        $this->change(self::MONTHLY);

        $this->assertSame(0, $this->pastCount());
    }

    /** Правка каталога потом не трогает месяцы, которые уже закреплены за прежним сроком. */
    public function test_remembered_past_does_not_follow_the_catalog(): void
    {
        $this->change(self::MONTHLY);
        $this->service->update(['start_day' => [5]]);

        $this->assertSame(['2026-07-20', '2026-10-20', '2027-01-20'], $this->screen());
    }

    public function test_reminders_and_month_closing_follow_the_same_dates(): void
    {
        $this->change(self::MONTHLY);
        Carbon::setTestNow('2027-02-10 10:00:00');

        $this->artisan('tasks:generate', ['--tenant' => $this->client->tenant_id, '--horizon' => 15])->assertSuccessful();
        $reminders = TaskReminder::where('client_id', $this->client->id)->orderBy('due_date')->get()
            ->map(fn ($r) => $r->due_date->toDateString())->all();
        $this->assertSame(['2026-10-20', '2027-01-20', '2027-02-17'], array_slice($reminders, -3));
        $this->assertNotContains('2026-11-17', $reminders);

        $board = app(MonthClosingBoard::class);
        $dues  = (new \ReflectionMethod($board, 'dues'))->invoke(
            $board, $this->service, $this->client->serviceSchedules()->first(), $this->client->pastSchedules()->get(),
            CarbonImmutable::parse('2026-10-01'), CarbonImmutable::parse('2027-02-28'),
        );
        $this->assertSame(['2026-10-20', '2027-01-20', '2027-02-17'], array_keys($dues));
    }

    // ---- каталог ----

    /** Клиент без своего срока: каталог поменяли в январе, новое идёт с февраля. */
    public function test_catalog_change_works_from_next_month(): void
    {
        $this->service->update(self::MONTHLY);
        $this->assertSame(['2026-07-20', '2026-10-20', '2027-01-20'], $this->screen());

        Carbon::setTestNow('2027-02-10 10:00:00');
        $expected = ['2026-10-20', '2027-01-20', '2027-02-17'];
        $this->assertSame($expected, $this->screen());
        $this->assertSame($expected, $this->walk());

        $this->artisan('tasks:generate', ['--tenant' => $this->client->tenant_id, '--horizon' => 15])->assertSuccessful();
        $reminders = TaskReminder::where('client_id', $this->client->id)->orderBy('due_date')->get()
            ->map(fn ($r) => $r->due_date->toDateString())->all();
        $this->assertSame($expected, array_slice($reminders, -3));
    }

    public function test_catalog_change_taken_back_leaves_no_trace(): void
    {
        $this->service->update(self::MONTHLY);
        $this->service->update(['start_day' => [5]]);
        $this->assertSame(1, $this->service->pastSchedules()->count());

        $this->service->update(self::QUARTERLY);
        $this->assertSame(0, $this->service->pastSchedules()->count());
    }

    public function test_catalog_change_does_not_touch_client_with_own_schedule(): void
    {
        $this->client->serviceSchedules()->create(['service_id' => $this->service->id] + self::MONTHLY);
        $before = $this->screen();

        $this->service->update(['start_day' => [5]]);

        $this->assertSame($before, $this->screen());
    }

    /** Каталог и клиента поменяли в одном месяце: январь всё равно по самому первому сроку. */
    public function test_catalog_and_client_changed_in_the_same_month(): void
    {
        $this->service->update(self::MONTHLY);
        $this->change(self::MONTHLY); // тот же срок, но уже свой: прошлое терять нельзя

        Carbon::setTestNow('2027-02-10 10:00:00');
        $this->assertSame(['2026-10-20', '2027-01-20', '2027-02-17'], $this->screen());
        $this->assertSame(['2026-10-20', '2027-01-20', '2027-02-17'], $this->walk());
    }

    /** Каталог меняли в январе, клиент ушёл на свой срок в марте: оба перехода на месте. */
    public function test_client_leaves_catalog_that_already_has_history(): void
    {
        $this->service->update(self::MONTHLY);
        Carbon::setTestNow('2027-03-10 10:00:00');
        $this->change(['start_day' => [25]] + self::MONTHLY);

        Carbon::setTestNow('2027-04-10 10:00:00');
        $expected = ['2026-10-20', '2027-01-20', '2027-02-17', '2027-03-17', '2027-04-25'];
        $this->assertSame($expected, $this->screen());
        $this->assertSame($expected, $this->walk());
    }

    /** Клиент вернулся к каталогу, пока шёл по своему сроку каталог менялся. */
    public function test_client_returns_to_catalog_that_changed_meanwhile(): void
    {
        $this->client->serviceSchedules()->create(['service_id' => $this->service->id, 'start_day' => [25]] + self::MONTHLY);
        $this->service->update(self::MONTHLY);
        Carbon::setTestNow('2027-02-10 10:00:00');
        $this->change(null);

        Carbon::setTestNow('2027-03-10 10:00:00');
        $this->assertSame(['2027-01-25', '2027-02-25', '2027-03-17'], array_slice($this->screen(), -3));
    }

    public function test_service_outside_estimates_remembers_nothing(): void
    {
        $service = Service::create(['name' => 'Свободный ' . uniqid(), 'cost' => 0] + self::QUARTERLY);
        $service->update(self::MONTHLY);

        $this->assertSame(0, $service->pastSchedules()->count());
    }

    public function test_renaming_service_is_not_a_schedule_change(): void
    {
        $this->service->update(['name' => 'Новое имя ' . uniqid()] + self::QUARTERLY);

        $this->assertSame(0, $this->service->pastSchedules()->count());
    }
}
