<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ClientServiceSchedule;
use App\Models\Employee;
use App\Models\Estimate;
use App\Models\Module;
use App\Models\Periodicity;
use App\Models\Role;
use App\Models\Service;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Срок из окна «изменить» в смете записывается общей кнопкой сохранения (17.12.2026).
 *
 * Раньше окно писало срок само, и общая кнопка оставалась серой «Изменений нет»:
 * люди не понимали, сохранилось или нет. Теперь окно только проверяет срок и
 * показывает подпись, а запись идёт вместе со сметой.
 */
class EstimateScheduleSaveTest extends TestCase
{
    use DatabaseTransactions;

    private Employee $admin;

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

        Periodicity::firstOrCreate(['name' => 'Ежемесячно'], ['kind' => 'monthly']);

        $role   = Role::firstOrCreate(['name' => Role::ADMIN], ['display_name' => 'Администратор']);
        $module = Module::firstOrCreate(['name' => 'clients'], ['display_name' => 'Клиенты', 'is_active' => true]);

        $this->admin = Employee::create([
            'full_name' => 'Тест Админ', 'position' => 'Админ',
            'email' => 'sched_admin_' . uniqid() . '@test.kg', 'password' => bcrypt('x'),
            'role_id' => $role->id, 'status' => Employee::STATUS_ACTIVE,
        ]);
        $this->admin->modules()->attach($module->id);
    }

    private function client(): Client
    {
        return Client::create([
            'name' => 'ТОО Срок ' . uniqid(),
            'inn' => strtoupper(substr(md5(uniqid()), 0, 12)),
            'responsible_employee_id' => $this->admin->id,
        ]);
    }

    private function service(): Service
    {
        return Service::create([
            'name' => 'БП со сроком ' . uniqid(), 'cost' => 0,
            'periodicity' => 'Ежемесячно', 'start_day' => [10],
        ]);
    }

    private function overrideFor(Client $client, Service $service): ?ClientServiceSchedule
    {
        return ClientServiceSchedule::where('client_id', $client->id)
            ->where('service_id', $service->id)
            ->first();
    }

    private function saveEstimate(Client $client, array $schedules, string $notes = '')
    {
        return $this->actingAs($this->admin, 'employee')
            ->postJson("/clients/{$client->id}/estimate", [
                'notes' => $notes, 'tariff_bps' => [], 'extras' => [], 'closed' => [],
                'schedules' => $schedules,
            ]);
    }

    /** Окно показывает новый срок, но в базу ничего не пишет. */
    public function test_preview_shows_new_deadline_without_saving(): void
    {
        $client  = $this->client();
        $service = $this->service();

        $this->actingAs($this->admin, 'employee')
            ->postJson("/clients/{$client->id}/services/{$service->id}/schedule/preview", [
                'periodicity' => 'Ежемесячно', 'start_day' => [20],
            ])
            ->assertOk()
            ->assertJsonPath('is_custom', true)
            ->assertJsonPath('schedule.start_day', [20]);

        $this->assertNull($this->overrideFor($client, $service));
    }

    /** Сброс в окне показывает срок из каталога и тоже ничего не пишет. */
    public function test_preview_reset_shows_catalog_deadline_without_deleting(): void
    {
        $client  = $this->client();
        $service = $this->service();
        ClientServiceSchedule::create([
            'client_id' => $client->id, 'service_id' => $service->id,
            'periodicity' => 'Ежемесячно', 'start_day' => [25],
        ]);

        $this->actingAs($this->admin, 'employee')
            ->postJson("/clients/{$client->id}/services/{$service->id}/schedule/preview", ['reset' => true])
            ->assertOk()
            ->assertJsonPath('is_custom', false)
            ->assertJsonPath('schedule.start_day', [10]);

        $this->assertNotNull($this->overrideFor($client, $service));
    }

    public function test_estimate_save_writes_deadline(): void
    {
        $client  = $this->client();
        $service = $this->service();

        $this->saveEstimate($client, [[
            'service_id' => $service->id, 'reset' => false,
            'periodicity' => 'Ежемесячно', 'start_day' => [20],
        ]])->assertOk()->assertJsonPath('success', true);

        $this->assertSame([20], $this->overrideFor($client, $service)?->start_day);
    }

    public function test_estimate_save_resets_deadline_to_catalog(): void
    {
        $client  = $this->client();
        $service = $this->service();
        ClientServiceSchedule::create([
            'client_id' => $client->id, 'service_id' => $service->id,
            'periodicity' => 'Ежемесячно', 'start_day' => [25],
        ]);

        $this->saveEstimate($client, [['service_id' => $service->id, 'reset' => true]])->assertOk();

        $this->assertNull($this->overrideFor($client, $service));
    }

    /** Ошибка в сроке не даёт сохранить смету наполовину: не пишется ничего. */
    public function test_bad_deadline_blocks_whole_save(): void
    {
        $client  = $this->client();
        $service = $this->service();

        $this->saveEstimate($client, [[
            'service_id' => $service->id, 'reset' => false, 'periodicity' => 'Ежемесячно',
        ]], 'не должно записаться')
            ->assertStatus(422)
            ->assertJsonPath('message', 'Выбрана периодичность — укажите день срока, иначе задачи по этому БП создаваться не будут.');

        $this->assertNull($this->overrideFor($client, $service));
        $this->assertNull(Estimate::where('client_id', $client->id)->value('notes'));
    }

    /** Без сроков в запросе сохранение сметы чужие сроки не трогает. */
    public function test_save_without_schedules_keeps_existing_deadline(): void
    {
        $client  = $this->client();
        $service = $this->service();
        ClientServiceSchedule::create([
            'client_id' => $client->id, 'service_id' => $service->id,
            'periodicity' => 'Ежемесячно', 'start_day' => [25],
        ]);

        $this->saveEstimate($client, [])->assertOk();

        $this->assertSame([25], $this->overrideFor($client, $service)?->start_day);
    }
}
