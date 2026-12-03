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
use App\Models\Tenant;
use App\Models\WorkClockSegment;
use App\Models\WorkGapLabel;
use App\Services\WorkPhoto\DayPhoto;
use App\Services\WorkPhoto\GroupColors;
use App\Services\WorkPhoto\PeopleCircle;
use App\Services\WorkPhoto\PeriodPhoto;
use App\Services\WorkPhoto\TeamDay;
use App\Services\WorkPhoto\TeamPeriod;
use App\Services\WorkPhoto\WorkNorm;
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
        // «Не учтено» с 01.12.2026 = норма 8 ч − таймер, забытый таймер нормы не закрывает
        $this->assertSame(8 * 3600 - 6000, $photo['unrecorded']);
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
        $this->assertLessThanOrEqual(4, $queries, 'отрезки, плановые и внеплановые задачи, подписи пробелов, по одному запросу');
    }

    // ── Лента, полоса, раскладки (этап 2б) ────────────────────────────────

    public function test_feed_goes_by_time_with_gaps_between_tasks(): void
    {
        $a = $this->planned('Банковские выписки', 'Банк, касса, платежи');
        $b = $this->adhoc('Справка для банка');

        // 09:00-10:00, пробел 3 минуты (мелкий, не строка), 10:03-10:30, пробел час, 11:30-12:00
        $this->segment($a, '2026-11-30 03:00:00', '2026-11-30 04:00:00', 'paused');
        $this->segment($b, '2026-11-30 04:03:00', '2026-11-30 04:30:00', 'completed');
        $this->segment($a, '2026-11-30 05:30:00', '2026-11-30 06:00:00', 'completed');

        $feed = $this->photo('2026-11-30')['feed'];

        // Последний пробел до конца рабочего дня, 12:00–18:00
        $this->assertSame(['task', 'task', 'gap', 'task', 'gap'], array_column($feed, 'type'));
        $this->assertSame('10:30', $feed[2]['from']);
        $this->assertSame(3600, $feed[2]['seconds']);
        $this->assertSame(['12:00', '18:00'], [$feed[4]['from'], $feed[4]['to']]);
        $this->assertSame('Банк, касса, платежи', $feed[0]['group']);
        $this->assertSame('#0F766E', $feed[0]['color']);
        $this->assertSame('Без группы', $feed[1]['group']);
        $this->assertTrue($feed[1]['adhoc']);
    }

    public function test_quick_closes_in_a_row_become_one_line_and_skip_the_bar(): void
    {
        $long = $this->planned('Первичка', 'Сбор и первичка');
        $this->segment($long, '2026-11-30 03:00:00', '2026-11-30 03:30:00', 'paused');

        // Пять закрытий по минуте подряд
        for ($i = 0; $i < 5; $i++) {
            $start = CarbonImmutable::parse('2026-11-30 03:31:00')->addMinutes($i * 2);
            $this->segment($this->planned('Быстрая ' . $i), $start, $start->addSeconds(60), 'completed');
        }

        // Одиночное короткое между длинными остаётся обычной строкой
        $this->segment($long, '2026-11-30 03:41:00', '2026-11-30 04:00:00', 'completed');
        $this->segment($this->planned('Одна быстрая'), '2026-11-30 04:00:30', '2026-11-30 04:01:00', 'completed');

        $photo = $this->photo('2026-11-30');
        $feed  = $photo['feed'];

        $this->assertSame(['task', 'fast', 'task', 'task', 'gap'], array_column($feed, 'type'), 'в конце пробел до 18:00');
        $this->assertSame(5, $feed[1]['count']);
        $this->assertSame(300, $feed[1]['seconds']);
        $this->assertSame('09:31', $feed[1]['from']);

        $this->assertCount(2, array_filter($photo['bar']['blocks'], fn ($b) => $b['kind'] === 'task'), 'на полосе только два длинных куска');
        $this->assertSame(30 * 60 + 19 * 60 + 300 + 30, $photo['recorded'], 'в «Записано» быстрые идут');
    }

    public function test_stopped_timer_is_pale_on_bar_and_left_out_of_shares(): void
    {
        $a = $this->planned('Зарплата', 'ЗП, кадры, соцфонд');
        $b = $this->planned('Отчёт', 'Налоги и отчётность');

        $this->segment($a, '2026-11-30 03:00:00', '2026-11-30 04:00:00', 'paused');
        $this->segment($b, '2026-11-30 08:00:00', '2026-11-30 14:00:00', WorkClockSegment::END_AUTO_STOP);

        $photo = $this->photo('2026-11-30');

        $kinds = array_column(array_values(array_filter($photo['bar']['blocks'], fn ($b) => $b['kind'] !== 'gap')), 'kind');
        $this->assertSame(['task', 'stopped'], $kinds);
        $this->assertTrue($photo['bar']['stopped']);
        $this->assertSame(['ЗП, кадры, соцфонд'], array_column($photo['byGroup'], 'name'));
        $this->assertSame([$this->client->name], array_column($photo['byClient'], 'name'));

        // Полоса 9-18, хотя забытый таймер дошёл до 20:00: в рамку идёт только его начало
        $this->assertSame('09:00', $photo['bar']['hours'][0]);
        $this->assertSame('18:00', end($photo['bar']['hours']));

        // Строка ленты помечена, после неё пробела до конца дня нет
        $last = end($photo['feed']);
        $this->assertTrue($last['stopped']);
    }

    public function test_bar_widens_for_early_start_and_late_finish(): void
    {
        $a = $this->planned('Рано');
        $this->segment($a, '2026-11-30 01:30:00', '2026-11-30 02:30:00', 'paused');   // 07:30-08:30
        $this->segment($a, '2026-11-30 13:00:00', '2026-11-30 13:40:00', 'completed'); // 19:00-19:40

        $hours = $this->photo('2026-11-30')['bar']['hours'];

        $this->assertSame('07:00', $hours[0]);
        $this->assertSame('20:00', end($hours));
    }

    public function test_group_colors_are_fixed_and_ignore_yo_and_latin_c(): void
    {
        $this->assertSame(GroupColors::for('Налоги и отчетность')['color'], GroupColors::for('Налоги и отчётность')['color']);
        $this->assertSame('#15803D', GroupColors::for('Закрытие 1C')['color']);
        $this->assertSame('#15803D', GroupColors::for('Закрытие 1С')['color']);
        $this->assertSame(GroupColors::NONE, GroupColors::for(null)['name']);
        $this->assertSame(GroupColors::NONE, GroupColors::for('  ')['name']);
        $this->assertSame(GroupColors::for('Новая группа')['color'], GroupColors::for('Новая группа')['color'], 'запасной цвет постоянный');
    }

    public function test_page_shows_bar_feed_and_shares(): void
    {
        $a = $this->planned('Банковские выписки', 'Банк, касса, платежи');
        $this->segment($a, '2026-11-30 03:00:00', '2026-11-30 04:00:00', 'paused');
        $this->segment($a, '2026-11-30 05:00:00', '2026-11-30 05:30:00', 'completed');

        $this->asVendor()
            ->get(route('work-photo.index', ['employee' => $this->accountant->id, 'date' => '2026-11-30']))
            ->assertOk()
            ->assertSee('День по часам')
            ->assertSee('Лента дня')
            ->assertSee('09:00–10:00')
            ->assertSee('Не учтено')
            ->assertSee('На что ушло время')
            ->assertSee('По клиентам')
            ->assertSee('Банк, касса, платежи');
    }

    // ── Круг людей и команда (этап 5а) ────────────────────────────────────

    public function test_head_accountant_sees_own_clients_team_and_nobody_else(): void
    {
        $this->tenant->setWorkPhotoEnabled(true);

        $head     = $this->withBuhtasks($this->employee(Role::HEAD_ACCOUNTANT));
        $outsider = $this->employee(Role::ACCOUNTANT);
        $mine     = Client::create(['name' => 'ООО Главбуха ' . uniqid(), 'inn' => 'HEAD' . substr(uniqid(), -8), 'responsible_employee_id' => $head->id]);
        $this->assign($mine, $this->accountant);

        $this->assertEqualsCanonicalizing([$head->id, $this->accountant->id], PeopleCircle::of($head, false));

        $this->segment($this->planned('Её задача'), '2026-12-01 03:00:00', '2026-12-01 04:00:00', 'paused');
        $this->segment($this->planned('Чужая'), '2026-12-01 03:00:00', '2026-12-01 05:00:00', 'paused', ['employee_id' => $outsider->id]);

        $this->actingAs($head, 'employee')->get(route('work-photo.index'))
            ->assertOk()
            ->assertSee('Команда · 1 декабря, вторник')
            ->assertSee($this->accountant->full_name)
            ->assertDontSee($outsider->full_name);

        // Её день открывается, чужой нет: вместо него свой
        $this->actingAs($head, 'employee')->get(route('work-photo.index', ['employee' => $this->accountant->id]))
            ->assertOk()->assertSee($this->accountant->full_name . ' · 1 декабря')->assertSee('← Команда');

        $this->actingAs($head, 'employee')->get(route('work-photo.index', ['employee' => $outsider->id]))
            ->assertOk()->assertDontSee($outsider->full_name)->assertSee('Команда · 1 декабря');
    }

    /**
     * Случай Азизы (Fineco, 03.12.2026): в команду не входят исполнители закрытых позиций,
     * исполнители у неактивных клиентов и другие главбухи. Бухгалтер с живой позицией входит.
     */
    public function test_head_accountant_team_is_only_live_items_and_no_other_leaders(): void
    {
        $head    = $this->employee(Role::HEAD_ACCOUNTANT);
        $mine    = Client::create(['name' => 'ООО Главбуха ' . uniqid(), 'inn' => 'HEAD' . substr(uniqid(), -8), 'responsible_employee_id' => $head->id]);
        $gone    = Client::create(['name' => 'ООО Ушёл ' . uniqid(), 'inn' => 'GONE' . substr(uniqid(), -8), 'responsible_employee_id' => $head->id, 'is_active' => false]);

        $live     = $this->employee(Role::ACCOUNTANT);
        $closed   = $this->employee(Role::ACCOUNTANT);
        $closing  = $this->employee(Role::ACCOUNTANT);
        $inactive = $this->employee(Role::ACCOUNTANT);
        $otherHead = $this->employee(Role::HEAD_ACCOUNTANT);
        $manager  = $this->employee(Role::MANAGER);

        $this->assign($mine, $live);
        $this->assign($mine, $closed);
        $this->assign($mine, $closing);
        $this->assign($gone, $inactive);
        $this->assign($mine, $otherHead);
        $this->assign($mine, $manager);

        // Закрыта вчера: задач больше нет. Закрыта до конца месяца: человек ещё работает.
        EstimateItem::where('assignee_id', $closed->id)->update(['tasks_end_at' => '2026-11-30']);
        EstimateItem::where('assignee_id', $closing->id)->update(['tasks_end_at' => '2026-12-31']);

        $this->assertEqualsCanonicalizing([$head->id, $live->id, $closing->id], PeopleCircle::of($head, false));
    }

    public function test_accountant_has_no_team_screen(): void
    {
        $this->tenant->setWorkPhotoEnabled(true);

        $this->actingAs($this->accountant, 'employee')->get(route('work-photo.index', ['view' => 'team']))
            ->assertOk()
            ->assertSee($this->accountant->full_name . ' · 1 декабря')
            ->assertDontSee('data-tabs', false);
    }

    public function test_manager_sees_whole_firm_idle_people_and_running_timers(): void
    {
        $this->tenant->setWorkPhotoEnabled(true);

        $manager = $this->employee(Role::MANAGER);
        $idle    = $this->employee(Role::ACCOUNTANT);

        $a = $this->planned('Банковские выписки', 'Банк, касса, платежи');
        $this->segment($a, '2026-12-01 03:00:00', '2026-12-01 04:00:00', 'paused');
        $a->forceFill(['status' => 'running', 'resumed_at' => '2026-12-01 09:30:00'])->saveQuietly();

        $this->actingAs($manager, 'employee')->get(route('work-photo.index'))
            ->assertOk()
            ->assertSee('Команда · 1 декабря')
            ->assertSee($this->accountant->full_name)
            ->assertSee('1 ч 30 мин')
            ->assertSee('Таймер не включали')
            ->assertSee($idle->full_name)
            ->assertSee('Сейчас в работе')
            ->assertSee('с 15:30');

        // Своя вкладка у руководителя тоже есть
        $this->actingAs($manager, 'employee')->get(route('work-photo.index', ['view' => 'me']))
            ->assertOk()->assertSee($manager->full_name . ' · 1 декабря');
    }

    public function test_team_numbers_match_the_persons_own_day(): void
    {
        $a = $this->planned('Первичка', 'Сбор и первичка');
        $this->segment($a, '2026-11-30 03:00:00', '2026-11-30 04:00:00', 'paused');
        $this->segment($a, '2026-11-30 05:00:00', '2026-11-30 05:20:00', 'completed');
        $this->segment($a, '2026-11-30 08:00:00', '2026-11-30 14:00:00', WorkClockSegment::END_AUTO_STOP);

        $team = (new TeamDay(CarbonImmutable::now()))->build(null, CarbonImmutable::parse('2026-11-30', DayPhoto::TIMEZONE));
        $row  = collect($team['rows'])->first(fn ($r) => $r['employee']->id === $this->accountant->id);
        $own  = $this->photo('2026-11-30');

        $this->assertSame($own['recorded'], $row['recorded']);
        $this->assertSame($own['unrecorded'], $row['unrecorded']);
        $this->assertSame($own['stopped'], $row['stopped']);
        $this->assertSame([], $team['now'], 'вчерашний день без «сейчас в работе»');
    }

    public function test_team_bars_share_one_hour_scale(): void
    {
        $early = $this->employee(Role::ACCOUNTANT);
        $this->segment($this->planned('Рано'), '2026-11-30 01:00:00', '2026-11-30 02:00:00', 'paused', ['employee_id' => $early->id]); // 07:00
        $this->segment($this->planned('Днём'), '2026-11-30 05:00:00', '2026-11-30 06:00:00', 'paused');

        $team = (new TeamDay(CarbonImmutable::now()))->build(null, CarbonImmutable::parse('2026-11-30', DayPhoto::TIMEZONE));

        $this->assertSame('07:00', $team['hours'][0]);
        foreach ($team['rows'] as $r) {
            $this->assertSame($team['hours'], $r['bar']['hours']);
        }
    }

    public function test_team_totals_by_group_and_heaviest_clients(): void
    {
        $second = $this->employee(Role::ACCOUNTANT);

        // Главный клиент: два человека, 1 ч + 30 мин; забытый таймер не идёт в итоги
        $this->segment($this->planned('Выписки', 'Банк, касса, платежи'), '2026-11-30 03:00:00', '2026-11-30 04:00:00', 'paused');
        $this->segment($this->planned('Первичка', 'Сбор и первичка'), '2026-11-30 04:00:00', '2026-11-30 04:30:00', 'completed', ['employee_id' => $second->id]);
        $this->segment($this->planned('Забыли'), '2026-11-30 08:00:00', '2026-11-30 14:00:00', WorkClockSegment::END_AUTO_STOP);

        // Ещё шесть клиентов поменьше, в топ попадут пять
        for ($i = 1; $i <= 6; $i++) {
            $client = Client::create(['name' => 'Клиент ' . $i . ' ' . uniqid(), 'inn' => 'HEAVY' . $i . substr(uniqid(), -6)]);
            $task   = $this->adhoc('Разовая ' . $i);
            $task->forceFill(['client_id' => $client->id])->saveQuietly();
            $start  = CarbonImmutable::parse('2026-11-30 06:00:00')->addMinutes($i * 10);
            $this->segment($task, $start, $start->addMinutes($i), 'completed', ['employee_id' => $second->id]);
        }

        $team = (new TeamDay(CarbonImmutable::now()))->build(null, CarbonImmutable::parse('2026-11-30', DayPhoto::TIMEZONE));

        $this->assertSame(3600 + 1800 + 21 * 60, $team['total']);

        $groups = collect($team['byGroup'])->keyBy('name');
        $this->assertSame(3600, $groups['Банк, касса, платежи']['seconds']);
        $this->assertSame(1800, $groups['Сбор и первичка']['seconds']);
        $this->assertSame(21 * 60, $groups[GroupColors::NONE]['seconds'], 'забытые 6 часов не вошли');
        $this->assertSame('Банк, касса, платежи', $team['byGroup'][0]['name']);
        $this->assertSame(54, $team['byGroup'][0]['part'], '3600 из 6660 секунд');

        $this->assertCount(TeamDay::HEAVY_CLIENTS, $team['heavy']);
        $this->assertSame($this->client->name, $team['heavy'][0]['name']);
        $this->assertSame(5400, $team['heavy'][0]['seconds']);
        $this->assertSame(2, $team['heavy'][0]['people']);
        $this->assertStringStartsWith('Клиент 6 ', $team['heavy'][1]['name']);
        $this->assertStringStartsWith('Клиент 3 ', $team['heavy'][4]['name'], 'клиенты 1 и 2 за бортом');

        $this->tenant->setWorkPhotoEnabled(true);
        $this->actingAs($this->employee(Role::MANAGER), 'employee')
            ->get(route('work-photo.index', ['date' => '2026-11-30']))
            ->assertOk()
            ->assertSee('Куда уходит время')
            ->assertSee('всего записано 1 ч 51 мин')
            ->assertSee('Самые тяжёлые клиенты')
            ->assertSee($this->client->name)
            ->assertSee('2 человека');
    }

    public function test_team_query_count_does_not_grow_with_people(): void
    {
        for ($e = 0; $e < 8; $e++) {
            $person = $this->employee(Role::ACCOUNTANT);
            for ($i = 0; $i < 10; $i++) {
                $start = CarbonImmutable::parse('2026-11-30 03:00:00')->addMinutes($e * 3 + $i * 20);
                $this->segment($this->planned('П' . $e . '-' . $i), $start, $start->addMinutes(10), 'completed', ['employee_id' => $person->id]);
            }
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $team = (new TeamDay(CarbonImmutable::now()))->build(null, CarbonImmutable::parse('2026-11-30', DayPhoto::TIMEZONE));
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertCount(8, $team['rows']);
        $this->assertLessThanOrEqual(5, $queries, 'отрезки, две таблицы задач, подписи, люди');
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


    // ── Этап 3а: неделя, месяц, норма ─────────────────────────────────────

    public function test_norm_is_eight_hours_on_weekdays_and_grows_through_today(): void
    {
        $at  = fn (string $d) => CarbonImmutable::parse($d, DayPhoto::TIMEZONE);
        $now = CarbonImmutable::now(); // вторник 01.12, 16:00 по Бишкеку

        $this->assertSame(8 * 3600, WorkNorm::forDay($at('2026-11-30'), $now), 'понедельник');
        $this->assertSame(0, WorkNorm::forDay($at('2026-11-28'), $now), 'суббота');
        $this->assertSame(0, WorkNorm::forDay($at('2026-11-27'), $now), 'до начала записи');
        $this->assertSame(0, WorkNorm::forDay($at('2026-12-02'), $now), 'завтра');
        $this->assertSame(intdiv(8 * 3600 * 7, 9), WorkNorm::forDay($at('2026-12-01'), $now), '7 из 9 часов дня прошло');
        $this->assertSame(0, WorkNorm::forDay($at('2026-12-01'), CarbonImmutable::parse('2026-12-01 02:00:00', 'UTC')), 'до 9:00');
        $this->assertSame(50, WorkNorm::percent(4 * 3600, 8 * 3600));
        $this->assertNull(WorkNorm::percent(3600, 0));
    }

    public function test_week_sums_its_days_and_counts_norm_only_for_weekdays_so_far(): void
    {
        $a = $this->planned('Выписки', 'Банк, касса, платежи');
        $this->segment($a, '2026-11-30 03:00:00', '2026-11-30 05:00:00', 'paused');      // пн 09:00–11:00
        $this->segment($a, '2026-11-30 17:30:00', '2026-11-30 18:30:00', 'completed');   // пн 23:30 – вт 00:30
        $this->segment($a, '2026-12-01 04:00:00', '2026-12-01 05:00:00', 'paused');      // вт 10:00–11:00
        $this->segment($a, '2026-12-01 06:00:00', '2026-12-01 09:00:00', WorkClockSegment::END_AUTO_STOP);

        $week = (new PeriodPhoto(CarbonImmutable::now()))
            ->build($this->accountant, PeriodPhoto::WEEK, CarbonImmutable::parse('2026-12-01', DayPhoto::TIMEZONE));

        $this->assertSame('2026-11-30', $week['start']->format('Y-m-d'));
        $this->assertSame('2026-12-06', $week['lastDay']->format('Y-m-d'));
        $this->assertSame(['2026-11-30', '2026-12-01'], array_map(fn ($d) => $d['day']->format('Y-m-d'), $week['days']), 'будущих дней нет');

        // Полночь делит отрезок, каждый день совпадает со своей страницей
        foreach (['2026-11-30', '2026-12-01'] as $i => $date) {
            $this->assertSame($this->photo($date)['recorded'], $week['days'][$i]['recorded'], $date);
            $this->assertSame($this->photo($date)['unrecorded'], $week['days'][$i]['unrecorded'], $date);
        }
        $this->assertSame(2 * 3600 + 30 * 60, $week['days'][0]['recorded']);
        $this->assertSame(30 * 60 + 3600, $week['days'][1]['recorded']);
        $this->assertSame(4 * 3600, $week['recorded']);
        $this->assertSame(3 * 3600, $week['stopped']);
        $this->assertSame(1, $week['stoppedCount']);

        $norm = 8 * 3600 + intdiv(8 * 3600 * 7, 9);
        $this->assertSame($norm, $week['norm']);
        $this->assertSame((int) round(4 * 3600 / $norm * 100), $week['percent']);
        $this->assertSame(2, $week['worked']);

        $this->assertSame([['name' => 'Банк, касса, платежи', 'seconds' => 4 * 3600]],
            array_map(fn ($g) => ['name' => $g['name'], 'seconds' => $g['seconds']], $week['byGroup']), 'забытый таймер не в раскладке');
        $this->assertSame($week['hours'], $week['days'][0]['bar']['hours'], 'часы у всех дней одни');
    }

    public function test_weekend_work_shows_without_norm_and_days_before_records_are_skipped(): void
    {
        $this->segment($this->planned('Субботняя'), '2026-11-28 05:00:00', '2026-11-28 06:00:00', 'completed');

        $week = (new PeriodPhoto(CarbonImmutable::now()))
            ->build($this->accountant, PeriodPhoto::WEEK, CarbonImmutable::parse('2026-11-28', DayPhoto::TIMEZONE));

        $this->assertSame('2026-11-23', $week['start']->format('Y-m-d'));
        $this->assertSame(['2026-11-28'], array_map(fn ($d) => $d['day']->format('Y-m-d'), $week['days']), 'воскресенье без работы не показываем');
        $this->assertSame(0, $week['norm']);
        $this->assertNull($week['percent']);
        $this->assertNull($week['days'][0]['percent']);
    }

    public function test_month_lists_weekdays_without_timer_too(): void
    {
        $this->segment($this->planned('Первичка'), '2026-11-30 03:00:00', '2026-11-30 04:00:00', 'paused');

        $month = (new PeriodPhoto(CarbonImmutable::now()))
            ->build($this->accountant, PeriodPhoto::MONTH, CarbonImmutable::parse('2026-12-01', DayPhoto::TIMEZONE));

        $this->assertSame('2026-12-01', $month['start']->format('Y-m-d'));
        $this->assertCount(1, $month['days']);
        $this->assertTrue($month['days'][0]['empty'], 'сегодня таймер ещё не запускали');
        $this->assertSame(0, $month['worked']);

        $nov = (new PeriodPhoto(CarbonImmutable::now()))
            ->build($this->accountant, PeriodPhoto::MONTH, CarbonImmutable::parse('2026-11-30', DayPhoto::TIMEZONE));
        $this->assertSame(['2026-11-30'], array_map(fn ($d) => $d['day']->format('Y-m-d'), $nov['days']));
        $this->assertSame(8 * 3600, $nov['norm']);
        $this->assertSame(13, $nov['percent']);
    }

    public function test_period_query_count_stays_at_three(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $start = CarbonImmutable::parse('2026-11-30 03:00:00')->addMinutes($i * 40);
            $this->segment($i % 2 ? $this->planned('П' . $i) : $this->adhoc('В' . $i), $start, $start->addMinutes(30), 'completed');
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $month = (new PeriodPhoto(CarbonImmutable::now()))
            ->build($this->accountant, PeriodPhoto::MONTH, CarbonImmutable::parse('2026-11-30', DayPhoto::TIMEZONE));
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(20 * 30 * 60, $month['recorded']);
        $this->assertLessThanOrEqual(4, $queries, 'отрезки, две таблицы задач, подписи');
    }

    public function test_week_page_switches_and_walks_back_to_the_first_week(): void
    {
        $this->tenant->setWorkPhotoEnabled(true);
        $this->segment($this->planned('Выписки', 'Банк, касса, платежи'), '2026-11-30 03:00:00', '2026-11-30 05:00:00', 'paused');

        $page = $this->actingAs($this->accountant, 'employee')->get(route('work-photo.index', ['period' => 'week']));
        $page->assertOk()
            ->assertSee($this->accountant->full_name . ' · неделя 30 ноября – 6 декабря')
            ->assertSee('data-periods', false)
            ->assertSee('Дни недели')
            ->assertSee('Пн, 30 ноя')
            ->assertSee('25% нормы', false)
            ->assertSee('На что ушло время за неделю')
            ->assertSee(route('work-photo.index', ['date' => '2026-11-28', 'period' => 'week']))
            ->assertSee(route('work-photo.index', ['date' => '2026-11-30']), false)
            ->assertDontSee('aria-label="Вперёд"', false);

        // Неделя 23–29 ноября открывается по 28.11, раньше назад нельзя
        $this->actingAs($this->accountant, 'employee')
            ->get(route('work-photo.index', ['date' => '2026-11-28', 'period' => 'week']))
            ->assertOk()
            ->assertSee('неделя 23–29 ноября')
            ->assertSee('На этой неделе таймер не запускали')
            ->assertDontSee('aria-label="Назад"', false)
            ->assertSee('aria-label="Вперёд"', false);

        $this->actingAs($this->accountant, 'employee')
            ->get(route('work-photo.index', ['period' => 'month', 'date' => '2026-11-30']))
            ->assertOk()->assertSee('ноябрь 2026')->assertSee('Дни месяца');

        // Мусор в period значит день
        $this->actingAs($this->accountant, 'employee')
            ->get(route('work-photo.index', ['period' => 'year', 'date' => '2026-11-30']))
            ->assertOk()->assertSee('30 ноября, понедельник')->assertSee('Доля от нормы')->assertSee('25%');
    }

    // ── Этап 3б: команда за неделю и месяц ───────────────────────────────

    public function test_team_week_rows_match_each_persons_own_week(): void
    {
        $second = $this->employee(Role::ACCOUNTANT);
        $idle   = $this->employee(Role::ACCOUNTANT);

        $a = $this->planned('Выписки', 'Банк, касса, платежи');
        $this->segment($a, '2026-11-30 03:00:00', '2026-11-30 09:00:00', 'paused');            // пн 6 ч
        $this->segment($a, '2026-12-01 03:00:00', '2026-12-01 04:00:00', 'completed');         // вт 1 ч
        $this->segment($a, '2026-12-01 05:00:00', '2026-12-01 08:00:00', WorkClockSegment::END_AUTO_STOP);
        $this->segment($this->planned('Первичка', 'Сбор и первичка'), '2026-11-30 04:00:00', '2026-11-30 05:00:00', 'paused', ['employee_id' => $second->id]);

        $day  = CarbonImmutable::parse('2026-12-01', DayPhoto::TIMEZONE);
        $team = (new TeamPeriod(CarbonImmutable::now()))->build(null, PeriodPhoto::WEEK, $day);
        $rows = collect($team['rows'])->keyBy(fn ($r) => $r['employee']->id);

        foreach ([$this->accountant, $second] as $person) {
            $own = (new PeriodPhoto(CarbonImmutable::now()))->build($person, PeriodPhoto::WEEK, $day);
            $this->assertSame($own['recorded'], $rows[$person->id]['recorded']);
            $this->assertSame($own['unrecorded'], $rows[$person->id]['unrecorded']);
            $this->assertSame($own['norm'], $rows[$person->id]['norm']);
            $this->assertSame($own['percent'], $rows[$person->id]['percent']);
        }

        $mine = $rows[$this->accountant->id];
        $this->assertSame(7 * 3600, $mine['recorded']);
        $this->assertSame(1, $mine['stoppedCount']);
        $this->assertSame(2, $mine['worked']);
        $this->assertSame(['mid', 'low'], array_column($mine['cells'], 'level'), 'пн 6 из 8 ч = 75%, вт 1 ч из нормы к 16:00');
        $this->assertContains($idle->id, collect($team['idle'])->pluck('id')->all());
        $this->assertSame(7 * 3600 + 3600, $team['total']);
        $this->assertSame('Банк, касса, платежи', $team['byGroup'][0]['name']);
    }

    public function test_team_month_compares_with_previous_month_from_january(): void
    {
        Carbon::setTestNow('2027-01-15 12:00:00');
        $a = $this->planned('Выписки', 'Банк, касса, платежи');
        $this->segment($a, '2026-12-01 03:00:00', '2026-12-01 07:00:00', 'paused');   // декабрь 4 ч
        $this->segment($a, '2027-01-11 03:00:00', '2027-01-11 11:00:00', 'paused');   // январь 8 ч

        $jan = (new TeamPeriod(CarbonImmutable::now()))->build(null, PeriodPhoto::MONTH, CarbonImmutable::parse('2027-01-11', DayPhoto::TIMEZONE));
        $row = collect($jan['rows'])->first(fn ($r) => $r['employee']->id === $this->accountant->id);

        $this->assertTrue($jan['compare']);
        $this->assertSame(4 * 3600, $row['before']['recorded']);
        $this->assertSame(23 * 8 * 3600, $row['before']['norm'], 'будни декабря 2026');
        $this->assertSame(2, $row['before']['percent']);

        $dec = (new TeamPeriod(CarbonImmutable::now()))->build(null, PeriodPhoto::MONTH, CarbonImmutable::parse('2026-12-10', DayPhoto::TIMEZONE));
        $this->assertFalse($dec['compare'], 'ноябрь записан не целиком');

        $this->tenant->setWorkPhotoEnabled(true);
        $this->actingAs($this->employee(Role::MANAGER), 'employee')
            ->get(route('work-photo.index', ['period' => 'month', 'date' => '2027-01-11']))
            ->assertOk()->assertSee('Нагрузка за месяц')->assertSee('в декабре 2%');

        // И в месяце одного человека
        $this->actingAs($this->accountant, 'employee')
            ->get(route('work-photo.index', ['period' => 'month', 'date' => '2027-01-11']))
            ->assertOk()->assertSee('в декабре 2%');
    }

    public function test_norm_starts_on_the_day_the_person_was_added(): void
    {
        $newcomer = $this->employee(Role::ACCOUNTANT);
        $newcomer->forceFill(['created_at' => '2026-12-01 03:00:00'])->saveQuietly();
        $this->segment($this->planned('Первая'), '2026-12-01 04:00:00', '2026-12-01 05:00:00', 'paused', ['employee_id' => $newcomer->id]);

        $team = (new TeamPeriod(CarbonImmutable::now()))->build(null, PeriodPhoto::WEEK, CarbonImmutable::parse('2026-12-01', DayPhoto::TIMEZONE));
        $row  = collect($team['rows'])->first(fn ($r) => $r['employee']->id === $newcomer->id);

        $this->assertSame(intdiv(8 * 3600 * 7, 9), $row['norm'], 'понедельник 30.11 его ещё не было');
        $this->assertSame('off', $row['cells'][0]['level']);

        $own = (new PeriodPhoto(CarbonImmutable::now()))->build($newcomer->fresh(), PeriodPhoto::WEEK, CarbonImmutable::parse('2026-12-01', DayPhoto::TIMEZONE));
        $this->assertSame($row['norm'], $own['norm']);
    }

    public function test_settled_days_are_remembered_and_yesterday_is_recounted(): void
    {
        $a = $this->planned('Выписки');
        $this->segment($a, '2026-11-28 03:00:00', '2026-11-28 05:00:00', 'paused');   // суббота, окончательный день
        $this->segment($a, '2026-11-30 03:00:00', '2026-11-30 04:00:00', 'paused');   // вчера, ночью могут дописать

        $build = fn () => collect((new TeamPeriod(CarbonImmutable::now()))
            ->build(null, PeriodPhoto::MONTH, CarbonImmutable::parse('2026-11-30', DayPhoto::TIMEZONE))['rows'])
            ->first(fn ($r) => $r['employee']->id === $this->accountant->id);

        $this->assertSame(3 * 3600, $build()['recorded']);

        // Отрезки исчезли из базы: суббота осталась в памяти, вчера посчитано заново
        WorkClockSegment::query()->where('employee_id', $this->accountant->id)->delete();
        $this->segment($a, '2026-11-30 03:00:00', '2026-11-30 03:30:00', 'paused');

        $this->assertSame(2 * 3600 + 30 * 60, $build()['recorded']);
    }

    public function test_team_week_page_and_query_count(): void
    {
        $this->tenant->setWorkPhotoEnabled(true);
        $manager = $this->employee(Role::MANAGER);
        for ($e = 0; $e < 6; $e++) {
            $person = $this->employee(Role::ACCOUNTANT);
            $this->segment($this->planned('П' . $e), '2026-11-30 03:00:00', '2026-11-30 05:00:00', 'paused', ['employee_id' => $person->id]);
        }
        $this->segment($this->planned('Моя'), '2026-11-30 03:00:00', '2026-11-30 05:00:00', 'paused');

        DB::flushQueryLog();
        DB::enableQueryLog();
        $team = (new TeamPeriod(CarbonImmutable::now()))->build(null, PeriodPhoto::MONTH, CarbonImmutable::parse('2026-11-30', DayPhoto::TIMEZONE));
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertCount(7, $team['rows']);
        $this->assertLessThanOrEqual(5, $queries, 'отрезки, две таблицы задач, подписи, люди');

        $this->actingAs($manager, 'employee')->get(route('work-photo.index', ['period' => 'week']))
            ->assertOk()
            ->assertSee('Команда · неделя 30 ноября – 6 декабря')
            ->assertSee('data-periods', false)
            ->assertSee('Кто чем был занят на неделе')
            ->assertSee('Куда уходит время за неделю')
            ->assertSee('data-cell="low"', false)
            ->assertSee('Таймер за неделю не включали')
            ->assertSee(route('work-photo.index', ['employee' => $this->accountant->id, 'period' => 'week']))
            ->assertDontSee('Сейчас в работе');

        // От человека назад к команде за ту же неделю
        $this->actingAs($manager, 'employee')
            ->get(route('work-photo.index', ['employee' => $this->accountant->id, 'period' => 'week']))
            ->assertOk()
            ->assertSee($this->accountant->full_name . ' · неделя 30 ноября – 6 декабря')
            ->assertSee(route('work-photo.index', ['period' => 'week']));
    }

    // ── Этап 4: подписи пробелов ──────────────────────────────────────────

    public function test_signed_gaps_move_from_unrecorded_to_other_work_and_lunch(): void
    {
        $a = $this->planned('Выписки', 'Банк, касса, платежи');
        $this->segment($a, '2026-11-30 03:00:00', '2026-11-30 04:00:00', 'paused');   // 09:00–10:00
        $this->segment($a, '2026-11-30 05:00:00', '2026-11-30 06:00:00', 'paused');   // пробел 10:00–11:00
        $this->segment($a, '2026-11-30 07:30:00', '2026-11-30 08:00:00', 'paused');   // пробел 12:00–13:30
        $this->label('2026-11-30 04:00:00', '2026-11-30 05:00:00', 'calls');
        $this->label('2026-11-30 06:00:00', '2026-11-30 07:30:00', 'lunch');

        $day = $this->photo('2026-11-30');

        $this->assertSame(2 * 3600 + 1800, $day['recorded']);
        $this->assertSame(3600, $day['other']);
        $this->assertSame(5400, $day['lunch']);
        $this->assertSame(8 * 3600 - 9000 - 3600, $day['unrecorded'], 'норма − таймер − прочая работа, обед норму не трогает');

        $gaps = array_values(array_filter($day['feed'], fn ($r) => $r['type'] === 'gap'));
        $this->assertSame(['calls', 'lunch', null], array_column($gaps, 'label'), 'вечерний пробел 14:00–18:00 не подписан');
        $this->assertSame(['other', 'lunch'], array_values(array_column(array_filter($day['bar']['blocks'], fn ($b) => in_array($b['kind'], ['other', 'lunch'])), 'kind')));
        $this->assertContains('Звонки и переписка', array_column($day['byGroup'], 'name'), 'прочая работа в «на что ушло время»');
        $this->assertNotContains('Обед', array_column($day['byGroup'], 'name'));

        // Доля нормы: таймер и прочая работа, обед нет
        $week = (new PeriodPhoto(CarbonImmutable::now()))->build($this->accountant, PeriodPhoto::WEEK, CarbonImmutable::parse('2026-11-30', DayPhoto::TIMEZONE));
        $this->assertSame((int) round((2.5 * 3600 + 3600) / (8 * 3600) * 100), $week['days'][0]['percent']);
        $this->assertSame(3600, $week['other']);
        $this->assertSame(5400, $week['lunch']);
    }

    public function test_label_counts_only_where_the_gap_still_is(): void
    {
        $a = $this->planned('Выписки');
        $this->segment($a, '2026-11-30 03:00:00', '2026-11-30 04:00:00', 'paused');
        $this->segment($a, '2026-11-30 06:00:00', '2026-11-30 07:00:00', 'paused');
        $this->label('2026-11-30 04:00:00', '2026-11-30 06:00:00', 'meeting');
        // Потом в подписанный пробел легла работа на полчаса
        $this->segment($a, '2026-11-30 05:00:00', '2026-11-30 05:30:00', 'paused');

        $day = $this->photo('2026-11-30');

        $this->assertSame(2 * 3600 + 1800, $day['recorded']);
        $this->assertSame(3600 + 1800, $day['other'], 'полчаса таймера не задвоились');
        $this->assertSame(8 * 3600 - 9000 - 5400, $day['unrecorded']);
    }

    public function test_person_labels_own_gap_and_can_take_it_back(): void
    {
        $this->tenant->setWorkPhotoEnabled(true);
        $a = $this->planned('Выписки');
        $this->segment($a, '2026-11-30 03:00:00', '2026-11-30 04:00:00', 'paused');
        $this->segment($a, '2026-11-30 05:00:00', '2026-11-30 06:00:00', 'paused');

        $gap = ['date' => '2026-11-30', 'start' => strtotime('2026-11-30 04:00:00 UTC'), 'end' => strtotime('2026-11-30 05:00:00 UTC')];

        $page = $this->actingAs($this->accountant, 'employee')->get(route('work-photo.index', ['date' => '2026-11-30']));
        $page->assertOk()->assertSee('Чем вы были заняты?')->assertSee('data-gap-buttons', false);

        $this->actingAs($this->accountant, 'employee')
            ->from(route('work-photo.index', ['date' => '2026-11-30']))
            ->post(route('work-photo.label'), $gap + ['label' => 'lunch'])
            ->assertRedirect(route('work-photo.index', ['date' => '2026-11-30']) . '#gap-' . $gap['start']);

        $this->assertSame(3600, $this->photo('2026-11-30')['lunch']);

        // Другая кнопка заменяет подпись, пустая снимает
        $this->actingAs($this->accountant, 'employee')->post(route('work-photo.label'), $gap + ['label' => 'waiting']);
        $this->assertSame(1, WorkGapLabel::count());
        $this->assertSame(3600, $this->photo('2026-11-30')['other']);

        $this->actingAs($this->accountant, 'employee')->post(route('work-photo.label'), $gap + ['label' => '']);
        $this->assertSame(0, WorkGapLabel::count());
        $this->assertSame(8 * 3600 - 7200, $this->photo('2026-11-30')['unrecorded']);

        // Промежуток, залезающий на работу по таймеру, не проходит: понятная надпись, а не
        // страница ошибки. Чужая кнопка тоже не проходит.
        $this->actingAs($this->accountant, 'employee')
            ->from(route('work-photo.index', ['date' => '2026-11-30']))
            ->post(route('work-photo.label'), ['end' => $gap['end'] + 600] + $gap + ['label' => 'lunch'])
            ->assertRedirect(route('work-photo.index', ['date' => '2026-11-30']))
            ->assertSessionHas('error');
        $this->assertSame(0, WorkGapLabel::count());
        $this->actingAs($this->accountant, 'employee')
            ->post(route('work-photo.label'), $gap + ['label' => 'vacation'])->assertSessionHasErrors('label');
    }

    /**
     * Сегодня последний промежуток тянется до «сейчас», и пока человек выбирал кнопку, его
     * конец ушёл вперёд. Раньше сервер искал точное совпадение и отвечал 422 (Аделя, Fineco,
     * 03.12.2026). Подпись того, что человек видел на экране, должна проходить.
     */
    public function test_label_on_todays_growing_gap_survives_the_minute_spent_choosing(): void
    {
        $this->tenant->setWorkPhotoEnabled(true);
        $this->segment($this->planned('Выписки'), '2026-12-01 03:00:00', '2026-12-01 04:00:00', 'paused');

        // Страницу открыли в 10:00 UTC (16:00 Бишкек): промежуток 04:00–10:00, тянется до сейчас
        $seen = ['date' => '2026-12-01', 'start' => strtotime('2026-12-01 04:00:00 UTC'), 'end' => strtotime('2026-12-01 10:00:00 UTC')];

        Carbon::setTestNow('2026-12-01 10:03:00');

        $this->actingAs($this->accountant, 'employee')
            ->from(route('work-photo.index'))
            ->post(route('work-photo.label'), $seen + ['label' => 'calls'])
            ->assertRedirect(route('work-photo.index') . '#gap-' . $seen['start']);

        $this->assertSame(1, WorkGapLabel::count());
    }

    /**
     * Случай Динары (Fineco, 03.12.2026): работа в 00:12 не растягивает день до полуночи.
     * Ночь и вечер после 18:00 не «не учтено» и не подписываются, сама работа видна и записана.
     */
    public function test_night_and_late_work_do_not_open_gaps_outside_work_hours(): void
    {
        $this->tenant->setWorkPhotoEnabled(true);
        $a = $this->planned('ГИМНИЛИ');
        // Бишкек = UTC+6: 00:12–00:26 ночью, 12:35–13:00 днём, 19:00–19:30 вечером
        $this->segment($a, '2026-11-29 18:12:00', '2026-11-29 18:26:00', 'paused');
        $this->segment($a, '2026-11-30 06:35:00', '2026-11-30 07:00:00', 'paused');
        $this->segment($a, '2026-11-30 13:00:00', '2026-11-30 13:30:00', 'paused');

        $day  = $this->photo('2026-11-30');
        $gaps = array_values(array_filter($day['feed'], fn ($r) => $r['type'] === 'gap'));

        $this->assertSame((14 + 25 + 30) * 60, $day['recorded']);
        $this->assertSame([['09:00', '12:35'], ['13:00', '18:00']], array_map(fn ($g) => [$g['from'], $g['to']], $gaps));
        $this->assertSame(8 * 3600 - 69 * 60, $day['unrecorded']);

        // Дыру «ночь до утра» подписать нельзя: на «Другое» 12 часов прочей работы не выйдет
        $this->actingAs($this->accountant, 'employee')
            ->from(route('work-photo.index', ['date' => '2026-11-30']))
            ->post(route('work-photo.label'), ['date' => '2026-11-30', 'start' => strtotime('2026-11-29 18:26:00 UTC'), 'end' => strtotime('2026-11-30 06:35:00 UTC'), 'label' => 'other'])
            ->assertSessionHas('error');
        $this->assertSame(0, WorkGapLabel::count());
    }

    public function test_manager_sees_label_but_cannot_set_it_for_someone(): void
    {
        $this->tenant->setWorkPhotoEnabled(true);
        $manager = $this->employee(Role::MANAGER);
        $a = $this->planned('Выписки');
        $this->segment($a, '2026-11-30 03:00:00', '2026-11-30 04:00:00', 'paused');
        $this->segment($a, '2026-11-30 05:00:00', '2026-11-30 06:00:00', 'paused');
        $this->label('2026-11-30 04:00:00', '2026-11-30 05:00:00', 'meeting');

        $this->actingAs($manager, 'employee')
            ->get(route('work-photo.index', ['employee' => $this->accountant->id, 'date' => '2026-11-30']))
            ->assertOk()->assertSee('Совещание')->assertDontSee('data-gap-buttons', false);

        // Подпись всегда пишется на того, кто нажал: день бухгалтера она не трогает. У
        // руководителя этот час пустой в его собственном дне, и подпись ложится туда.
        $this->actingAs($manager, 'employee')->post(route('work-photo.label'), [
            'date' => '2026-11-30', 'start' => strtotime('2026-11-30 04:00:00 UTC'), 'end' => strtotime('2026-11-30 05:00:00 UTC'), 'label' => 'lunch',
        ])->assertRedirect();
        $this->assertSame(['meeting'], WorkGapLabel::where('employee_id', $this->accountant->id)->pluck('label')->all());
        $this->assertSame(['lunch'], WorkGapLabel::where('employee_id', $manager->id)->pluck('label')->all());

        $this->tenant->setWorkPhotoEnabled(false);
        $this->actingAs($this->accountant->fresh(), 'employee')->post(route('work-photo.label'), [
            'date' => '2026-11-30', 'start' => 1, 'end' => 2, 'label' => 'lunch',
        ])->assertNotFound();
    }

    public function test_label_on_a_remembered_day_reaches_team_month(): void
    {
        $this->tenant->setWorkPhotoEnabled(true);
        $a = $this->planned('Выписки');
        $this->segment($a, '2026-11-28 03:00:00', '2026-11-28 04:00:00', 'paused');   // суббота, день в памяти
        $this->segment($a, '2026-11-28 05:00:00', '2026-11-28 06:00:00', 'paused');

        $team = fn () => collect((new TeamPeriod(CarbonImmutable::now()))
            ->build(null, PeriodPhoto::MONTH, CarbonImmutable::parse('2026-11-28', DayPhoto::TIMEZONE))['rows'])
            ->first(fn ($r) => $r['employee']->id === $this->accountant->id);

        $this->assertSame(0, $team()['other']);
        $this->assertSame(8 * 3600, $team()['unrecorded'], 'суббота без нормы, понедельник 30.11 без таймера: вся норма');

        $this->actingAs($this->accountant, 'employee')->post(route('work-photo.label'), [
            'date' => '2026-11-28', 'start' => strtotime('2026-11-28 04:00:00 UTC'), 'end' => strtotime('2026-11-28 05:00:00 UTC'), 'label' => 'calls',
        ])->assertRedirect();

        $this->assertSame(3600, $team()['other'], 'память дня сброшена');

        $this->actingAs($this->employee(Role::MANAGER), 'employee')
            ->get(route('work-photo.index', ['period' => 'month', 'date' => '2026-11-28']))
            ->assertOk()->assertSee('прочая 1 ч 00 мин')
            ->assertDontSee('Объяснено')->assertDontSee('Команда записала');
    }

    // ── «Не учтено» от нормы (01.12.2026) ─────────────────────────────────

    public function test_one_long_timer_leaves_the_rest_of_the_norm_unrecorded(): void
    {
        // Случай Аделя: один «Старт» в 11:20, «Завершить» в 14:17, больше таймер не включали
        $a = $this->planned('Банковские выписки');
        $this->segment($a, '2026-11-30 05:20:00', '2026-11-30 08:17:00', 'completed');

        $day = $this->photo('2026-11-30');
        $this->assertSame(2 * 3600 + 57 * 60, $day['recorded']);
        $this->assertSame(8 * 3600 - (2 * 3600 + 57 * 60), $day['unrecorded'], 'раньше было 0');

        $gaps = array_values(array_filter($day['feed'], fn ($r) => $r['type'] === 'gap'));
        $this->assertSame([['09:00', '11:20'], ['14:17', '18:00']], array_map(fn ($g) => [$g['from'], $g['to']], $gaps), 'утро и вечер видны');
        $this->assertSame(['gap' => 2, 'task' => 1], array_count_values(array_column($day['bar']['blocks'], 'kind')), 'утро и вечер на полосе штриховкой');

        // Утренний пробел можно подписать, он идёт в прочую работу
        $this->label('2026-11-30 03:00:00', '2026-11-30 05:20:00', 'meeting');
        $day = $this->photo('2026-11-30');
        $this->assertSame(2 * 3600 + 20 * 60, $day['other']);
        $this->assertSame(8 * 3600 - (2 * 3600 + 57 * 60) - (2 * 3600 + 20 * 60), $day['unrecorded']);

        // Сегодня в 16:00 норма к этому часу, вечерний пробел до текущей минуты
        $this->segment($a, '2026-12-01 05:20:00', '2026-12-01 08:17:00', 'completed');
        $today = $this->photo('2026-12-01');
        $this->assertSame(intdiv(8 * 3600 * 7, 9) - (2 * 3600 + 57 * 60), $today['unrecorded']);
        $this->assertSame('16:00', end($today['feed'])['to']);

        // Выходной: нормы нет, не учтено 0, утренних пробелов нет
        $this->segment($a, '2026-11-28 05:20:00', '2026-11-28 08:17:00', 'completed');
        $sat = $this->photo('2026-11-28');
        $this->assertSame(0, $sat['unrecorded']);
        $this->assertSame(['task'], array_column($sat['feed'], 'type'));
    }

    public function test_unrecorded_is_the_same_in_day_week_and_team(): void
    {
        $this->segment($this->planned('Выписки'), '2026-11-30 05:20:00', '2026-11-30 08:17:00', 'completed');

        $at   = CarbonImmutable::parse('2026-12-01', DayPhoto::TIMEZONE);
        $week = (new PeriodPhoto(CarbonImmutable::now()))->build($this->accountant, PeriodPhoto::WEEK, $at);
        $team = collect((new TeamPeriod(CarbonImmutable::now()))->build(null, PeriodPhoto::WEEK, $at)['rows'])
            ->first(fn ($r) => $r['employee']->id === $this->accountant->id);
        $day  = (new TeamDay(CarbonImmutable::now()))->build(null, CarbonImmutable::parse('2026-11-30', DayPhoto::TIMEZONE));
        $mon  = collect($day['rows'])->first(fn ($r) => $r['employee']->id === $this->accountant->id);

        $monday = 8 * 3600 - (2 * 3600 + 57 * 60);
        $today  = intdiv(8 * 3600 * 7, 9);   // вторник без таймера: вся норма к 16:00

        $this->assertSame($monday, $this->photo('2026-11-30')['unrecorded']);
        $this->assertSame($monday, $mon['unrecorded']);
        $this->assertSame($monday, $week['days'][0]['unrecorded']);
        $this->assertSame($today, $week['days'][1]['unrecorded']);
        $this->assertSame($monday + $today, $week['unrecorded']);
        $this->assertSame($monday + $today, $team['unrecorded']);
    }

    public function test_header_timer_leads_to_own_day_when_page_is_open(): void
    {
        $this->tenant->setMicroworldEnabled(true);

        $this->actingAs($this->accountant, 'employee')->get(route('microworld.index'))
            ->assertOk()->assertDontSee('data-clock-photo', false);

        $this->tenant->setWorkPhotoEnabled(true);
        $this->actingAs($this->accountant->fresh(), 'employee')->get(route('microworld.index'))
            ->assertOk()->assertSee('data-clock-photo', false)
            ->assertSee(route('work-photo.index', ['view' => 'me']), false);
    }

    // ── Помощники ─────────────────────────────────────────────────────────

    private function photo(string $day): array
    {
        return (new DayPhoto(CarbonImmutable::now()))
            ->build($this->accountant, CarbonImmutable::parse($day, DayPhoto::TIMEZONE));
    }

    private function label(string $start, string $end, string $label): void
    {
        WorkGapLabel::create(['employee_id' => $this->accountant->id, 'started_at' => $start, 'ended_at' => $end, 'label' => $label]);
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

    private function planned(string $name, ?string $group = null): BuhTaskLog
    {
        $service = Service::create([
            'name' => $name . ' ' . uniqid(), 'periodicity' => 'Ежемесячно',
            'start_day' => [5], 'is_active' => true, 'service_group' => $group,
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

    private function withBuhtasks(Employee $employee): Employee
    {
        $employee->modules()->attach(Module::where('name', 'buhtasks')->value('id'));

        return $employee;
    }

    private function assign(Client $client, Employee $assignee): void
    {
        $service = Service::create(['name' => 'Услуга ' . uniqid(), 'periodicity' => 'Ежемесячно', 'start_day' => [5], 'is_active' => true]);
        $estimate = Estimate::firstOrCreate(['client_id' => $client->id], ['total' => 0]);
        $estimate->items()->create([
            'service_id' => $service->id, 'type' => 'recurring', 'name' => $service->name,
            'periodicity' => 'Ежемесячно', 'cost' => 0, 'quantity' => 1, 'total' => 0, 'sort_order' => 0,
            'assignee_id' => $assignee->id,
        ]);
    }

    private function employee(string $role): Employee
    {
        // Заведён давно: норма с 3б считается со дня, когда человека завели
        return tap(Employee::create([
            'full_name' => 'Сотрудник ' . $role . ' ' . uniqid(), 'position' => $role,
            'email' => 'photo.' . $role . '.' . uniqid() . '@example.com', 'password' => 'secret123',
            'role_id' => Role::where('name', $role)->value('id'),
            'status' => Employee::STATUS_ACTIVE,
        ]), fn ($e) => $e->forceFill(['created_at' => '2026-01-01 00:00:00'])->saveQuietly());
    }
}
