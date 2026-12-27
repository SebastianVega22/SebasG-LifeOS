<?php

namespace Tests\Feature\Api;

use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VehicleExpensesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.nvidia.key' => 'nvapi-test-key',
            'services.nvidia.base_url' => 'https://integrate.api.nvidia.com/v1',
        ]);
    }

    public function test_user_can_track_vehicle_expenses_and_see_consolidated_total(): void
    {
        $user = User::factory()->create();
        $vehicle = $this->createVehicle($user);

        $created = $this->actingAs($user)->postJson("/api/v1/vehicles/{$vehicle->id}/expenses", [
            'category' => 'tolls',
            'description' => 'Peajes Bogotá - Medellín',
            'date' => '2026-12-20',
            'amount' => 85000,
            'odometer' => 12300,
            'notes' => 'Viaje familiar',
        ])->assertCreated()
            ->assertJsonPath('data.category', 'tolls')
            ->assertJsonPath('data.amount', '85000.00')
            ->assertJsonPath('data.odometer', '12300.00');

        $expenseId = $created->json('data.id');

        $this->actingAs($user)->postJson("/api/v1/vehicles/{$vehicle->id}/expenses", [
            'category' => 'car_wash',
            'description' => 'Lavado completo',
            'date' => '2026-12-21',
            'amount' => 25000,
        ])->assertCreated();

        $vehicle->fuelLogs()->create([
            'date' => '2026-12-20',
            'odometer' => 12300,
            'volume' => 10,
            'unit_price' => 16500,
            'total_cost' => 165000,
            'is_full_tank' => true,
            'source' => 'manual',
        ]);
        $vehicle->documents()->create([
            'type' => 'soat',
            'expiry_date' => '2027-01-01',
            'cost' => 450000,
        ]);

        $this->actingAs($user)->getJson("/api/v1/vehicles/{$vehicle->id}/expenses")
            ->assertOk()
            ->assertJsonCount(2, 'data.expenses')
            ->assertJsonPath('data.total', '110000.00');

        $this->actingAs($user)->getJson("/api/v1/vehicles/{$vehicle->id}")
            ->assertOk()
            ->assertJsonPath('data.summary.other_expenses_cost', '110000.00')
            ->assertJsonPath('data.summary.documents_cost', '450000.00')
            ->assertJsonPath('data.summary.total_fuel_cost', '165000.00')
            ->assertJsonPath('data.summary.total_vehicle_cost', '725000.00');

        $this->actingAs($user)->patchJson("/api/v1/vehicles/{$vehicle->id}/expenses/{$expenseId}", [
            'amount' => 90000,
            'category' => 'parking',
        ])->assertOk()
            ->assertJsonPath('data.amount', '90000.00')
            ->assertJsonPath('data.category', 'parking');

        $this->actingAs($user)->deleteJson("/api/v1/vehicles/{$vehicle->id}/expenses/{$expenseId}")
            ->assertNoContent();

        $this->assertDatabaseCount('vehicle_expenses', 1);
    }

    public function test_vehicle_expenses_are_scoped_to_owner_and_require_auto_module(): void
    {
        $user = User::factory()->create();
        $vehicle = $this->createVehicle($user);

        $expense = $this->actingAs($user)->postJson("/api/v1/vehicles/{$vehicle->id}/expenses", [
            'category' => 'other',
            'description' => 'Kit de carretera',
            'date' => '2026-12-22',
            'amount' => 60000,
        ])->assertCreated();

        $other = User::factory()->create();
        $this->actingAs($other)->getJson("/api/v1/vehicles/{$vehicle->id}/expenses")->assertNotFound();
        $this->actingAs($other)->deleteJson("/api/v1/vehicles/{$vehicle->id}/expenses/{$expense->json('data.id')}")->assertNotFound();

        $calendarOnly = User::factory()->create();
        $calendarOnly->forceFill(['enabled_modules' => ['calendar']])->save();
        $calendarVehicle = $this->createVehicle($calendarOnly);
        $this->actingAs($calendarOnly)->getJson("/api/v1/vehicles/{$calendarVehicle->id}/expenses")->assertForbidden();

        $this->actingAs($user)->postJson("/api/v1/vehicles/{$vehicle->id}/expenses", [
            'category' => 'not_allowed',
            'description' => 'Inválido',
            'date' => '2026-12-22',
            'amount' => 1000,
        ])->assertUnprocessable();
    }

    public function test_history_pdf_includes_other_expenses(): void
    {
        $user = User::factory()->create();
        $vehicle = $this->createVehicle($user);
        $vehicle->expenses()->create([
            'category' => 'tolls',
            'description' => 'Peaje autopista',
            'date' => '2026-12-20',
            'amount' => 45000,
        ]);

        $response = $this->actingAs($user)->get("/api/v1/vehicles/{$vehicle->id}/history-pdf")
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $content = $response->getContent();
        $this->assertIsString($content);
        $this->assertStringContainsString('OTROS GASTOS', strtoupper($content));
        $this->assertStringContainsString('Peaje autopista', $content);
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
