<?php

namespace Tests\Feature\Api;

use App\Enums\UserRole;
use App\Models\PicoPlacaCity;
use App\Models\User;
use App\Models\Vehicle;
use Database\Seeders\PicoPlacaCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ModulesGuidesAndPicoPlacaTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_registration_preserves_module_selection_order_and_creates_pending_guides(): void
    {
        $this->withHeader('Referer', 'http://localhost:5174')
            ->postJson('/api/v1/auth/register', [
                'name' => 'Ordered User',
                'email' => 'ordered@example.com',
                'password' => 'secret-password',
                'password_confirmation' => 'secret-password',
                'accept_terms' => true,
                'modules' => ['auto', 'calendar'],
            ])
            ->assertCreated()
            ->assertJsonPath('data.modules', ['auto', 'calendar'])
            ->assertJsonPath('data.guides.auto', 'pending')
            ->assertJsonPath('data.guides.calendar', 'pending');

        $user = User::query()->where('email', 'ordered@example.com')->firstOrFail();
        $this->assertSame(['auto', 'calendar'], $user->enabledModules());
        $this->assertDatabaseHas('user_guides', ['user_id' => $user->id, 'module' => 'auto', 'status' => 'pending']);
        $this->assertDatabaseHas('user_guides', ['user_id' => $user->id, 'module' => 'calendar', 'status' => 'pending']);
        $this->assertDatabaseMissing('user_guides', ['user_id' => $user->id, 'module' => 'finance']);

        $this->actingAs($user)->getJson('/api/v1/vehicles')->assertOk();
        $this->actingAs($user)->getJson('/api/v1/schedule/pillars')->assertOk();
        $this->actingAs($user)->getJson('/api/v1/finance/dashboard')->assertForbidden();
        $this->actingAs($user)->getJson('/api/v1/rewards/catalog')->assertOk();
    }

    public function test_guide_progress_can_be_completed_and_skipped_in_order(): void
    {
        $this->withHeader('Referer', 'http://localhost:5174')
            ->postJson('/api/v1/auth/register', [
                'name' => 'Guide User',
                'email' => 'guide@example.com',
                'password' => 'secret-password',
                'password_confirmation' => 'secret-password',
                'accept_terms' => true,
                'modules' => ['auto', 'calendar'],
            ])
            ->assertCreated();

        $user = User::query()->where('email', 'guide@example.com')->firstOrFail();

        $this->actingAs($user)->getJson('/api/v1/guides')
            ->assertOk()
            ->assertJsonPath('data.modules', ['auto', 'calendar'])
            ->assertJsonPath('data.guides.auto', 'pending')
            ->assertJsonPath('data.guides.calendar', 'pending');

        $this->actingAs($user)->postJson('/api/v1/guides/auto/complete')
            ->assertOk()
            ->assertJsonPath('data.guide.status', 'completed')
            ->assertJsonPath('data.user.guides.auto', 'completed')
            ->assertJsonPath('data.user.guides.calendar', 'pending');

        $this->actingAs($user)->postJson('/api/v1/guides/calendar/skip')
            ->assertOk()
            ->assertJsonPath('data.guide.status', 'skipped')
            ->assertJsonPath('data.user.guides.calendar', 'skipped');

        $this->assertDatabaseHas('user_guides', ['user_id' => $user->id, 'module' => 'auto', 'status' => 'completed']);
        $this->assertDatabaseHas('user_guides', ['user_id' => $user->id, 'module' => 'calendar', 'status' => 'skipped']);
    }

    public function test_super_admin_can_enable_disable_and_order_modules_for_a_user(): void
    {
        $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
        $target = User::factory()->create();

        $this->actingAs($target)->getJson('/api/v1/vehicles')->assertOk();

        $this->actingAs($admin)->patchJson("/api/v1/admin/users/{$target->id}", [
            'modules' => ['calendar', 'finance'],
        ])->assertOk()
            ->assertJsonPath('data.modules', ['calendar', 'finance']);

        $target->refresh();
        $this->assertSame(['calendar', 'finance'], $target->enabledModules());
        $this->actingAs($target)->getJson('/api/v1/vehicles')->assertForbidden();
        $this->actingAs($target)->getJson('/api/v1/schedule/pillars')->assertOk();
        $this->assertDatabaseHas('user_guides', ['user_id' => $target->id, 'module' => 'calendar', 'status' => 'pending']);

        $this->actingAs($admin)->postJson('/api/v1/admin/users', [
            'name' => 'Admin Created',
            'email' => 'admin-created@example.com',
            'password' => 'secret-password',
            'modules' => ['auto'],
        ])->assertCreated()->assertJsonPath('data.modules', ['auto']);
    }

    public function test_bogota_pico_y_placa_status_holiday_next_restriction_and_city_selection(): void
    {
        $this->seed(PicoPlacaCitySeeder::class);
        $city = PicoPlacaCity::query()->where('slug', 'bogota')->firstOrFail();
        $user = User::factory()->create();
        $vehicle = $this->createVehicle($user, ['plate' => 'ABC122', 'plate_last_digit' => '2']);
        $vehicle->update(['pico_placa_city_id' => $city->id, 'city_pico_placa' => 'Bogot?']);

        $this->actingAs($user)->getJson('/api/v1/vehicles/pico-placa-cities')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Bogotá');

        $response = $this->actingAs($user)->getJson("/api/v1/vehicles/{$vehicle->id}/pico-y-placa?date=2026-06-01")
            ->assertOk()
            ->assertJsonPath('data.configured', true)
            ->assertJsonPath('data.city.name', 'Bogotá')
            ->assertJsonPath('data.restricted', true)
            ->assertJsonPath('data.is_holiday', false)
            ->assertJsonPath('data.hours.start', '06:00')
            ->assertJsonPath('data.hours.end', '20:30');

        $this->assertNotNull($response->json('data.next_restriction'));
        $this->assertSame('2026-06-22', $response->json('data.next_restriction.date'));

        // 2026-06-08 is a holiday in the seeded calendar; no restriction applies.
        $this->actingAs($user)->getJson("/api/v1/vehicles/{$vehicle->id}/pico-y-placa?date=2026-06-08")
            ->assertOk()
            ->assertJsonPath('data.is_holiday', true)
            ->assertJsonPath('data.restricted', false);

        // Tuesday digits are 3,4, so last digit 2 is not restricted.
        $this->actingAs($user)->getJson("/api/v1/vehicles/{$vehicle->id}/pico-y-placa?date=2026-06-02")
            ->assertOk()
            ->assertJsonPath('data.restricted', false);

        $this->actingAs($user)->patchJson("/api/v1/vehicles/{$vehicle->id}", [
            'pico_placa_city_id' => $city->id,
        ])->assertOk()
            ->assertJsonPath('data.pico_placa_city_id', $city->id)
            ->assertJsonPath('data.city_pico_placa', 'Bogotá');

        $this->actingAs($user)->getJson("/api/v1/vehicles/{$vehicle->id}")
            ->assertOk()
            ->assertJsonPath('data.pico_placa.configured', true)
            ->assertJsonPath('data.pico_placa.city.name', 'Bogotá');

        $other = User::factory()->create();
        $this->actingAs($other)->getJson("/api/v1/vehicles/{$vehicle->id}/pico-y-placa")->assertNotFound();
    }

    public function test_pico_y_placa_reports_unconfigured_city_when_vehicle_has_no_city(): void
    {
        $this->seed(PicoPlacaCitySeeder::class);
        $user = User::factory()->create();
        $vehicle = $this->createVehicle($user);

        $this->actingAs($user)->getJson("/api/v1/vehicles/{$vehicle->id}/pico-y-placa")
            ->assertOk()
            ->assertJsonPath('data.configured', false)
            ->assertJsonPath('data.restricted', false);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createVehicle(User $user, array $overrides = []): Vehicle
    {
        return $user->vehicles()->create(array_merge([
            'brand' => 'Renault',
            'model' => 'Duster',
            'year' => 2016,
            'plate' => 'ABC123',
            'plate_last_digit' => '3',
            'fuel_type' => 'gasoline',
            'volume_unit' => 'gal',
            'current_odometer' => 0,
        ], $overrides));
    }
}
