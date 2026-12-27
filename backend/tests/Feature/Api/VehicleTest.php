<?php

namespace Tests\Feature\Api;

use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class VehicleTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_vehicle_endpoints_require_authentication(): void
    {
        $this->getJson('/api/v1/vehicles')->assertUnauthorized();
        $this->postJson('/api/v1/vehicles', [])->assertUnauthorized();
    }

    public function test_user_can_create_a_vehicle_and_plate_digit_is_automatic(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->postJson('/api/v1/vehicles', [
            'brand' => 'Chevrolet',
            'model' => 'Onix',
            'year' => 2022,
            'plate' => 'kal 123',
            'fuel_type' => 'gasoline',
            'tank_capacity' => 10.5,
            'volume_unit' => 'gal',
            'current_odometer' => 125400,
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.plate', 'KAL123')
            ->assertJsonPath('data.plate_last_digit', '3')
            ->assertJsonPath('data.current_odometer', '125400.00')
            ->assertJsonPath('data.tank_capacity', '10.50');

        $this->actingAs($user)->getJson('/api/v1/vehicles')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.brand', 'Chevrolet');
    }

    public function test_duplicate_plate_and_invalid_fuel_type_are_rejected(): void
    {
        $user = User::factory()->create();
        $this->createVehicle($user, ['plate' => 'ABC123']);

        $this->actingAs($user)->postJson('/api/v1/vehicles', [
            'brand' => 'Renault',
            'model' => 'Logan',
            'year' => 2020,
            'plate' => 'abc 123',
            'fuel_type' => 'gasoline',
        ])->assertUnprocessable()->assertJsonValidationErrors(['plate']);

        $this->actingAs($user)->postJson('/api/v1/vehicles', [
            'brand' => 'Renault',
            'model' => 'Logan',
            'year' => 2020,
            'plate' => 'XYZ987',
            'fuel_type' => 'steam',
        ])->assertUnprocessable()->assertJsonValidationErrors(['fuel_type']);
    }

    public function test_a_user_cannot_access_another_users_vehicle(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $vehicle = $this->createVehicle($owner);

        $this->actingAs($other)->getJson("/api/v1/vehicles/{$vehicle->id}")->assertNotFound();
        $this->actingAs($other)->postJson("/api/v1/vehicles/{$vehicle->id}/fuel-logs", [
            'date' => '2026-01-01',
            'odometer' => 1000,
            'volume' => 5,
        ])->assertNotFound();
    }

    public function test_odometer_integrity_rejects_lower_readings_and_manual_correction_overrides_it(): void
    {
        $user = User::factory()->create();
        $vehicle = $this->createVehicle($user, ['current_odometer' => 1000]);

        $this->actingAs($user)->postJson("/api/v1/vehicles/{$vehicle->id}/fuel-logs", [
            'date' => '2026-01-10',
            'odometer' => 1200,
            'volume' => 5,
            'total_cost' => 50000,
            'is_full_tank' => true,
        ])->assertCreated();

        $this->actingAs($user)->getJson("/api/v1/vehicles/{$vehicle->id}")
            ->assertJsonPath('data.vehicle.current_odometer', '1200.00');

        $this->actingAs($user)->postJson("/api/v1/vehicles/{$vehicle->id}/fuel-logs", [
            'date' => '2026-01-15',
            'odometer' => 1150,
            'volume' => 5,
            'total_cost' => 50000,
            'is_full_tank' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors(['odometer']);

        $this->actingAs($user)->postJson("/api/v1/vehicles/{$vehicle->id}/fuel-logs", [
            'date' => '2026-01-05',
            'odometer' => 1300,
            'volume' => 5,
            'total_cost' => 50000,
            'is_full_tank' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors(['odometer']);

        $this->actingAs($user)->postJson("/api/v1/vehicles/{$vehicle->id}/fuel-logs", [
            'date' => '2026-01-15',
            'odometer' => 1150,
            'volume' => 5,
            'total_cost' => 50000,
            'is_full_tank' => true,
            'manual_odometer_correction' => true,
        ])->assertCreated();

        $this->actingAs($user)->getJson("/api/v1/vehicles/{$vehicle->id}")
            ->assertJsonPath('data.vehicle.current_odometer', '1200.00');
    }

    public function test_full_to_full_consumption_accumulates_partial_tanks(): void
    {
        $user = User::factory()->create();
        $vehicle = $this->createVehicle($user);

        $logs = [
            ['date' => '2026-01-01', 'odometer' => 1000, 'volume' => 8, 'total_cost' => 80000, 'is_full_tank' => true],
            ['date' => '2026-01-05', 'odometer' => 1050, 'volume' => 2, 'total_cost' => 20000, 'is_full_tank' => false],
            ['date' => '2026-01-10', 'odometer' => 1300, 'volume' => 8, 'total_cost' => 80000, 'is_full_tank' => true],
            ['date' => '2026-01-20', 'odometer' => 1400, 'volume' => 4, 'total_cost' => 40000, 'is_full_tank' => false],
            ['date' => '2026-01-31', 'odometer' => 1600, 'volume' => 6, 'total_cost' => 60000, 'is_full_tank' => true],
        ];

        foreach ($logs as $log) {
            $this->actingAs($user)->postJson("/api/v1/vehicles/{$vehicle->id}/fuel-logs", $log)
                ->assertCreated();
        }

        $response = $this->actingAs($user)->getJson("/api/v1/vehicles/{$vehicle->id}/fuel-logs")
            ->assertOk();

        $response->assertJsonPath('data.metrics.efficiency', '30.00')
            ->assertJsonPath('data.metrics.efficiency_unit', 'km/gal')
            ->assertJsonPath('data.metrics.total_distance', '600.00')
            ->assertJsonPath('data.metrics.total_volume', '20.000')
            ->assertJsonPath('data.metrics.total_cost', '160000.00')
            ->assertJsonPath('data.metrics.cost_per_km', '266.66')
            ->assertJsonPath('data.metrics.pending_volume', '0.000')
            ->assertJsonCount(2, 'data.metrics.segments')
            ->assertJsonPath('data.metrics.segments.0.distance', '300.00')
            ->assertJsonPath('data.metrics.segments.0.volume', '10.000')
            ->assertJsonPath('data.metrics.segments.0.efficiency', '30.00');
    }

    public function test_partial_fills_without_a_closing_full_tank_do_not_produce_efficiency(): void
    {
        $user = User::factory()->create();
        $vehicle = $this->createVehicle($user);

        $this->actingAs($user)->postJson("/api/v1/vehicles/{$vehicle->id}/fuel-logs", [
            'date' => '2026-02-01',
            'odometer' => 1000,
            'volume' => 8,
            'total_cost' => 80000,
            'is_full_tank' => true,
        ])->assertCreated();

        $this->actingAs($user)->postJson("/api/v1/vehicles/{$vehicle->id}/fuel-logs", [
            'date' => '2026-02-05',
            'odometer' => 1100,
            'volume' => 4,
            'total_cost' => 40000,
            'is_full_tank' => false,
        ])->assertCreated();

        $this->actingAs($user)->getJson("/api/v1/vehicles/{$vehicle->id}/fuel-logs")
            ->assertOk()
            ->assertJsonPath('data.metrics.efficiency', null)
            ->assertJsonPath('data.metrics.pending_volume', '4.000');
    }

    public function test_fuel_total_cost_is_derived_from_unit_price_when_omitted(): void
    {
        $user = User::factory()->create();
        $vehicle = $this->createVehicle($user);

        $this->actingAs($user)->postJson("/api/v1/vehicles/{$vehicle->id}/fuel-logs", [
            'date' => '2026-03-01',
            'odometer' => 1000,
            'volume' => 8.5,
            'unit_price' => 16000,
            'fuel_grade' => 'corriente',
        ])->assertCreated()
            ->assertJsonPath('data.total_cost', '136000.00')
            ->assertJsonPath('data.volume', '8.500');
    }

    public function test_maintenance_items_feed_parts_cost_and_sync_matching_rules(): void
    {
        Carbon::setTestNow('2026-06-01 09:00:00');
        $user = User::factory()->create();
        $vehicle = $this->createVehicle($user, ['current_odometer' => 10000]);

        $rule = $this->actingAs($user)->postJson("/api/v1/vehicles/{$vehicle->id}/maintenance-rules", [
            'title' => 'Cambio de aceite',
            'category' => 'oil_filters',
            'interval_km' => 5000,
            'interval_months' => 6,
        ])->assertCreated()->json('data');

        $this->actingAs($user)->getJson("/api/v1/vehicles/{$vehicle->id}/maintenance-rules")
            ->assertOk()
            ->assertJsonPath('data.0.status', 'ok')
            ->assertJsonPath('data.0.color', 'green');

        $this->actingAs($user)->postJson("/api/v1/vehicles/{$vehicle->id}/maintenance-logs", [
            'date' => '2026-06-01',
            'odometer' => 14600,
            'type' => 'preventive',
            'category' => 'oil_filters',
            'shop_name' => 'Taller del barrio',
            'labor_cost' => 50000,
            'items' => [
                [
                    'part_name' => 'Aceite 20W-50',
                    'brand' => 'Mobil',
                    'quantity' => 4,
                    'unit_cost' => 35000,
                    'warranty_months' => 6,
                ],
                [
                    'part_name' => 'Filtro de aceite',
                    'part_number' => 'PF-123',
                    'quantity' => 1,
                    'unit_cost' => 25000,
                ],
            ],
        ])->assertCreated()
            ->assertJsonPath('data.parts_cost', '165000.00')
            ->assertJsonPath('data.total_cost', '215000.00')
            ->assertJsonCount(2, 'data.items');

        $this->actingAs($user)->getJson("/api/v1/vehicles/{$vehicle->id}")
            ->assertOk()
            ->assertJsonPath('data.vehicle.current_odometer', '14600.00')
            ->assertJsonPath('data.maintenance_rules.0.last_done_odometer', '14600.00')
            ->assertJsonPath('data.maintenance_rules.0.status', 'ok')
            ->assertJsonPath('data.summary.total_maintenance_cost', '215000.00');

        $this->actingAs($user)->postJson("/api/v1/vehicles/{$vehicle->id}/fuel-logs", [
            'date' => '2026-06-02',
            'odometer' => 19400,
            'volume' => 5,
            'total_cost' => 50000,
            'is_full_tank' => false,
        ])->assertCreated();

        $this->actingAs($user)->getJson("/api/v1/vehicles/{$vehicle->id}")
            ->assertOk()
            ->assertJsonPath('data.maintenance_rules.0.status', 'near')
            ->assertJsonPath('data.maintenance_rules.0.color', 'yellow')
            ->assertJsonPath('data.maintenance_rules.0.km_remaining', '200.00');
    }

    public function test_maintenance_rule_turns_red_when_overdue_by_date_and_requires_a_trigger(): void
    {
        Carbon::setTestNow('2026-06-01 09:00:00');
        $user = User::factory()->create();
        $vehicle = $this->createVehicle($user);

        $this->actingAs($user)->postJson("/api/v1/vehicles/{$vehicle->id}/maintenance-rules", [
            'title' => 'No trigger',
        ])->assertUnprocessable()->assertJsonValidationErrors(['interval_km']);

        $this->actingAs($user)->postJson("/api/v1/vehicles/{$vehicle->id}/maintenance-rules", [
            'title' => 'Kit de repartición',
            'category' => 'timing_belt',
            'interval_months' => 4,
            'last_done_date' => '2026-01-01',
            'last_done_odometer' => 80000,
        ])->assertCreated();

        $this->actingAs($user)->getJson("/api/v1/vehicles/{$vehicle->id}/maintenance-rules")
            ->assertOk()
            ->assertJsonPath('data.0.status', 'overdue')
            ->assertJsonPath('data.0.color', 'red')
            ->assertJsonPath('data.0.reason', 'date');
    }

    public function test_thresholds_are_configurable_through_user_settings(): void
    {
        Carbon::setTestNow('2026-06-01 09:00:00');
        $user = User::factory()->create();
        $user->forceFill(['settings' => ['vehicle' => ['near_km_pct' => 20, 'near_days' => 10]]])->save();

        $vehicle = $this->createVehicle($user, ['current_odometer' => 10000]);

        $this->actingAs($user)->postJson("/api/v1/vehicles/{$vehicle->id}/maintenance-rules", [
            'title' => 'Pastillas',
            'category' => 'brakes',
            'interval_km' => 5000,
            'last_done_odometer' => 10000,
        ])->assertCreated();

        $this->actingAs($user)->postJson("/api/v1/vehicles/{$vehicle->id}/fuel-logs", [
            'date' => '2026-06-01',
            'odometer' => 14100,
            'volume' => 5,
            'total_cost' => 50000,
        ])->assertCreated();

        $this->actingAs($user)->getJson("/api/v1/vehicles/{$vehicle->id}/maintenance-rules")
            ->assertOk()
            ->assertJsonPath('data.0.km_remaining', '900.00')
            ->assertJsonPath('data.0.status', 'near')
            ->assertJsonPath('data.0.color', 'yellow');
    }

    public function test_manual_odometer_correction_endpoint_updates_the_master_odometer(): void
    {
        $user = User::factory()->create();
        $vehicle = $this->createVehicle($user, ['current_odometer' => 50000]);

        $this->actingAs($user)->postJson("/api/v1/vehicles/{$vehicle->id}/odometer-correction", [
            'odometer' => 48500,
            'reason' => 'Typo at registration',
        ])->assertOk()->assertJsonPath('data.current_odometer', '48500.00');
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createVehicle(User $user, array $overrides = []): Vehicle
    {
        return $user->vehicles()->create(array_merge([
            'brand' => 'Chevrolet',
            'model' => 'Spark',
            'year' => 2021,
            'plate' => 'ABC123',
            'plate_last_digit' => '3',
            'fuel_type' => 'gasoline',
            'volume_unit' => 'gal',
            'current_odometer' => 0,
        ], $overrides));
    }
}
