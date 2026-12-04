<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\BuhAdhocTask;
use App\Models\ClientInvoice;
use App\Models\Employee;
use App\Models\Role;
use App\Models\Tenant;
use App\Services\Settlements\ClientPayback;
use App\Support\TenantContext;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Окупаемость на странице «Руководитель» (06.11.2026): деньги из счёта месяца, часы из
 * разреза дашборда, «мало данных» ниже половины задач с таймером. 09.11.2026 долг из блока
 * убрали, а в текущем месяце блок показывает прошлый, закрытый.
 *
 * Сегодня 06.11.2026, смотрим октябрь.
 */
class ClientPaybackTest extends TestCase
{
    use DatabaseTransactions;

    private Tenant $tenant;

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

        Carbon::setTestNow('2026-11-06 10:00:00');

        $this->tenant = Tenant::create([
            'name'   => 'Фирма окупаемости ' . uniqid(),
            'slug'   => 'payback-' . uniqid(),
            'status' => Tenant::STATUS_ACTIVE,
        ]);
        TenantContext::set($this->tenant);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_rate_average_tiers_and_groups(): void
    {
        $cheap  = $this->client('Дешёвый');
        $fair   = $this->client('Средний');
        $rich   = $this->client('Выгодный');
        $sloppy = $this->client('Без таймеров');
        $free   = $this->client('Без счёта');

        $this->invoice($cheap, 10000);   // 10 ч → 1 000 сом/ч
        $this->invoice($fair, 20000);    // 10 ч → 2 000
        $this->invoice($rich, 60000);    // 10 ч → 6 000
        $this->invoice($sloppy, 30000);  // таймер у 1 из 4 начатых

        $result = (new ClientPayback())->build([
            $cheap->id  => $this->row('Дешёвый', 10 * 3600, total: 5, pending: 1, withTime: 4),
            $fair->id   => $this->row('Средний', 10 * 3600, total: 4, pending: 0, withTime: 2),
            $rich->id   => $this->row('Выгодный', 10 * 3600, total: 3, pending: 0, withTime: 3),
            $sloppy->id => $this->row('Без таймеров', 2 * 3600, total: 4, pending: 0, withTime: 1),
            $free->id   => $this->row('Без счёта', 3 * 3600, total: 2, pending: 0, withTime: 2),
            0           => $this->row('Без компании', 3600, total: 1, pending: 0, withTime: 1),
        ], CarbonImmutable::create(2026, 10, 1));

        // Средний только по клиентам с данными: 90 000 / 30 ч
        $this->assertSame(3000, $result['summary']['avg']);
        $this->assertSame(['Дешёвый', 'Средний', 'Выгодный'], array_column($result['rated'], 'name'));
        $this->assertSame([1000, 2000, 6000], array_column($result['rated'], 'rate'));
        $this->assertSame(['worst', 'below', 'above'], array_column($result['rated'], 'tier'));

        $this->assertSame(['Без таймеров'], array_column($result['weak'], 'name'));
        $this->assertSame(25, $result['weak'][0]['share']);
        $this->assertNull($result['weak'][0]['rate']);

        // «Без компании» в таблицу не идёт
        $this->assertSame(['Без счёта'], array_column($result['unbilled'], 'name'));

        $this->assertSame(120000.0, $result['summary']['billed']);
        $this->assertSame(4, $result['summary']['billedCount']);
        // Начатых 4+4+3+4+2 = 17, с таймером 4+2+3+1+2 = 12
        $this->assertSame(71, $result['summary']['timedShare']);
    }

    public function test_unbilled_group_needs_hours_and_debt_is_not_shown(): void
    {
        $worked  = $this->client('Работали без счёта');
        $debtor  = $this->client('Только старый долг');

        // Старый неоплаченный счёт: долг есть, но в октябре ни счёта, ни часов
        $this->invoice($debtor, 15000, '2026-08-01', '2026-08-01');

        $result = (new ClientPayback())->build([
            $worked->id => $this->row('Работали без счёта', 2 * 3600, total: 1, pending: 0, withTime: 1),
            $debtor->id => $this->row('Только старый долг', 0, total: 0, pending: 0, withTime: 0),
        ], CarbonImmutable::create(2026, 10, 1));

        $this->assertSame(['Работали без счёта'], array_column($result['unbilled'], 'name'));
        $this->assertSame([], $result['rated']);
        $this->assertSame([], $result['weak']);
        $this->assertArrayNotHasKey('debt', $result['summary']);
    }

    public function test_current_month_shows_previous_closed_month(): void
    {
        $this->tenant->setSettlementsEnabled(true);
        $this->tenant->save();

        $client = $this->client('Октябрьский');
        $this->invoice($client, 20000);
        $this->invoice($client, 20000, '2026-11-01', '2026-11-01');

        $manager = $this->manager();

        foreach ([[10, 4 * 3600], [11, 3600]] as [$month, $seconds]) {
            BuhAdhocTask::create([
                'employee_id' => $manager->id, 'client_id' => $client->id, 'name' => 'Работа ' . $month,
                'cost' => 0, 'year' => 2026, 'month' => $month, 'due_day' => 5,
                'status' => 'completed', 'started_at' => '2026-' . $month . '-02 10:00:00',
                'completed_at' => '2026-' . $month . '-03 10:00:00', 'paused_seconds' => $seconds,
            ]);
        }

        // Ноябрь (текущий): блок про октябрь, 20 000 за 4 часа
        $payback = $this->actingAs($manager, 'employee')->get(route('dashboard.index'))
            ->assertOk()
            ->assertSee('Текущий месяц ещё идёт')
            ->viewData('payback');
        $this->assertSame('Октябрь 2026', $payback['monthLabel']);
        $this->assertTrue($payback['shifted']);
        $this->assertSame([5000], array_column($payback['rated'], 'rate'));

        // Октябрь, выбранный руками: те же числа, без пометки
        $payback = $this->actingAs($manager, 'employee')->get(route('dashboard.index', ['year' => 2026, 'month' => 10]))
            ->assertOk()
            ->assertDontSee('Текущий месяц ещё идёт')
            ->viewData('payback');
        $this->assertFalse($payback['shifted']);
        $this->assertSame([5000], array_column($payback['rated'], 'rate'));
    }

    /**
     * 04.12.2026, КЛВ: счёт на 0 сом при часах в таймере давал ставку 0, наибольшая ставка
     * тоже 0, и полоска в строке делила на ноль. Падала вся страница «Руководитель».
     */
    public function test_zero_invoice_does_not_break_dashboard(): void
    {
        $this->tenant->setSettlementsEnabled(true);
        $this->tenant->save();

        $client  = $this->client('Нулевой счёт');
        $this->invoice($client, 0);
        $manager = $this->manager();

        BuhAdhocTask::create([
            'employee_id' => $manager->id, 'client_id' => $client->id, 'name' => 'Работа',
            'cost' => 0, 'year' => 2026, 'month' => 10, 'due_day' => 5,
            'status' => 'completed', 'started_at' => '2026-10-02 10:00:00',
            'completed_at' => '2026-10-03 10:00:00', 'paused_seconds' => 2 * 3600,
        ]);

        $payback = $this->actingAs($manager, 'employee')->get(route('dashboard.index'))
            ->assertOk()
            ->assertSee('Нулевой счёт')
            ->viewData('payback');
        $this->assertSame([0], array_column($payback['rated'], 'rate'));
    }

    public function test_dashboard_shows_block_only_with_settlements(): void
    {
        $manager = $this->manager();

        $this->actingAs($manager, 'employee')->get(route('dashboard.index'))
            ->assertOk()
            ->assertDontSee('Окупаемость')
            ->assertDontSee('Куда уходит время')
            ->assertDontSee('Дисциплина по месяцам');

        $this->tenant->setSettlementsEnabled(true);
        $this->tenant->save();

        $this->actingAs($manager, 'employee')->get(route('dashboard.index'))
            ->assertOk()
            ->assertSee('Окупаемость')
            ->assertSee('Окупаемость');
    }

    // ── Этап 7 «Фото рабочего дня»: честные часы, стоимость часа, кто работал ──

    public function test_december_hours_come_from_timer_segments_with_cost_and_result(): void
    {
        $ok    = $this->client('В плюс');
        $loss  = $this->client('В минус');
        $free  = $this->client('Без счёта');
        $a     = $this->manager();
        $b     = $this->manager();

        $this->invoice($ok, 10000, '2026-12-01', '2026-12-01');
        $this->invoice($loss, 2000, '2026-12-01', '2026-12-01');

        $this->segment($ok, $a, '2026-12-03 03:00:00', 2 * 3600);
        $this->segment($ok, $b, '2026-12-04 03:00:00', 3600, 'adhoc');
        $this->segment($ok, $a, '2026-12-05 03:00:00', 3 * 3600, 'planned', 'auto_stop');   // забытый таймер не в счёт
        $this->segment($ok, $a, '2026-11-30 03:00:00', 5 * 3600);                           // ноябрь не в счёт
        $this->segment($loss, $a, '2026-12-10 03:00:00', 4 * 3600);
        $this->segment($free, $b, '2026-12-11 03:00:00', 3600);

        $hours = (new \App\Services\Settlements\ClientHours())->month(CarbonImmutable::create(2026, 12, 1));
        $this->assertSame(3 * 3600, $hours[$ok->id]['seconds']);
        $this->assertSame(3600, $hours[$ok->id]['adhoc']);
        $this->assertSame([[$a->full_name, 7200], [$b->full_name, 3600]],
            array_map(fn ($p) => [$p['name'], $p['seconds']], $hours[$ok->id]['people']));

        // Разрез дашборда врёт про часы (общее время задач), берём отрезки
        $result = (new ClientPayback())->build([
            $ok->id   => $this->row('В плюс', 20 * 3600, total: 2, pending: 0, withTime: 2),
            $loss->id => $this->row('В минус', 20 * 3600, total: 1, pending: 0, withTime: 1),
        ], CarbonImmutable::create(2026, 12, 1), $hours, 1000);

        $this->assertSame(['В минус', 'В плюс'], array_column($result['rated'], 'name'), 'сначала невыгодные');
        $this->assertSame([4000, 3000], array_column($result['rated'], 'cost'));
        $this->assertSame([-2000, 7000], array_column($result['rated'], 'result'));
        $this->assertSame([500, 3333], array_column($result['rated'], 'rate'));
        $this->assertSame(['Без счёта'], array_column($result['unbilled'], 'name'), 'работали без задач месяца и без счёта');
        $this->assertSame(-1000, $result['unbilled'][0]['result']);
        $this->assertSame(8000, $result['summary']['cost']);
        $this->assertSame(4000, $result['summary']['result']);
        $this->assertTrue($result['summary']['segments']);
    }

    public function test_without_hour_cost_there_is_no_result_and_order_is_by_rate(): void
    {
        $x = $this->client('Икс');
        $this->invoice($x, 5000);
        $result = (new ClientPayback())->build([$x->id => $this->row('Икс', 3600, total: 1, pending: 0, withTime: 1)],
            CarbonImmutable::create(2026, 10, 1));

        $this->assertNull($result['rated'][0]['cost']);
        $this->assertNull($result['rated'][0]['result']);
        $this->assertNull($result['summary']['result']);
        $this->assertFalse($result['summary']['segments'], 'октябрь считается по задачам, как раньше');
    }

    public function test_manager_sets_hour_cost_and_sees_result_and_people(): void
    {
        Carbon::setTestNow('2027-01-10 10:00:00');
        $this->tenant->setSettlementsEnabled(true);
        $this->tenant->save();

        $client  = $this->client('Ромашка');
        $manager = $this->manager();
        $this->invoice($client, 15000, '2026-12-01', '2026-12-01');
        $this->segment($client, $manager, '2026-12-03 03:00:00', 2 * 3600, 'adhoc');

        $this->actingAs($manager, 'employee')->get(route('dashboard.index'))
            ->assertOk()->assertSee('Стоимость часа работы')->assertDontSee('data-result', false);

        $this->actingAs($manager, 'employee')
            ->from(route('dashboard.index'))
            ->post(route('dashboard.hour-cost'), ['hour_cost' => 500])
            ->assertRedirect(route('dashboard.index') . '#payback');
        $this->assertSame(500, $this->tenant->fresh()->hourCost());

        $this->actingAs($manager, 'employee')->get(route('dashboard.index'))
            ->assertOk()
            ->assertSee('Декабрь 2026')
            ->assertSee('data-result', false)
            ->assertSee('+14 000', false)
            ->assertSee('кто работал')
            ->assertSee($manager->full_name)
            ->assertSee('Из них внеплановые задачи');

        // Пустое поле стирает, ерунда не проходит
        $this->actingAs($manager, 'employee')->post(route('dashboard.hour-cost'), ['hour_cost' => -5])->assertSessionHasErrors('hour_cost');
        $this->actingAs($manager, 'employee')->post(route('dashboard.hour-cost'), ['hour_cost' => ''])->assertRedirect();
        $this->assertNull($this->tenant->fresh()->hourCost());

        // Бухгалтер ставку не меняет
        $accountant = Employee::create([
            'full_name' => 'Бухгалтер', 'position' => 'Бухгалтер', 'email' => 'acc.' . uniqid() . '@example.com',
            'password' => 'secret123', 'role_id' => Role::where('name', Role::ACCOUNTANT)->value('id'), 'status' => Employee::STATUS_ACTIVE,
        ]);
        $this->actingAs($accountant, 'employee')->post(route('dashboard.hour-cost'), ['hour_cost' => 1]);
        $this->assertNull($this->tenant->fresh()->hourCost());
    }

    private function segment(Client $client, Employee $employee, string $start, int $seconds, string $type = 'planned', string $reason = 'completed'): void
    {
        $from = CarbonImmutable::parse($start, 'UTC');

        (new \App\Models\WorkClockSegment())->forceFill([
            'employee_id' => $employee->id, 'task_type' => $type, 'task_id' => random_int(1, 1000000),
            'client_id' => $client->id, 'started_at' => $from, 'ended_at' => $from->addSeconds($seconds),
            'seconds' => $seconds, 'end_reason' => $reason,
        ])->save();
    }

    private function manager(): Employee
    {
        return Employee::create([
            'full_name' => 'Руководитель окупаемости ' . uniqid(), 'position' => 'Директор',
            'email' => 'payback.' . uniqid() . '@example.com', 'password' => 'secret123',
            'role_id' => Role::where('name', Role::MANAGER)->value('id'),
            'status' => Employee::STATUS_ACTIVE,
        ]);
    }

    private function row(string $name, int $elapsed, int $total, int $pending, int $withTime): array
    {
        return ['name' => $name, 'elapsed' => $elapsed, 'total' => $total, 'pending' => $pending, 'with_time' => $withTime];
    }

    private function invoice(Client $client, float $total, string $period = '2026-10-01', string $issued = '2026-10-01'): ClientInvoice
    {
        static $number = 0;

        return ClientInvoice::create([
            'client_id' => $client->id,
            'period'    => $period,
            'number'    => ++$number,
            'issued_on' => $issued,
            'due_on'    => CarbonImmutable::parse($issued)->addDays(ClientInvoice::DUE_DAYS)->toDateString(),
            'amount'    => $total,
            'total'     => $total,
        ]);
    }

    private function client(string $name, array $attributes = []): Client
    {
        return Client::create(array_merge([
            'name'      => $name,
            'inn'       => '0611120262' . str_pad((string) (++self::$inn), 4, '0', STR_PAD_LEFT),
            'is_active' => true,
        ], $attributes));
    }
}
