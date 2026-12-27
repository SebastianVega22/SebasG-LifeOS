<?php

namespace Tests\Feature\Api;

use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleCatalogModel;
use Database\Seeders\VehicleCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class VehiclePhase3Test extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_catalog_seeder_is_queryable_and_creates_vehicle_cloning_specs_and_rules(): void
    {
        $this->seed(VehicleCatalogSeeder::class);
        $user = User::factory()->create();
        $model = VehicleCatalogModel::query()->where('model', 'Spark GT')->firstOrFail();

        $this->actingAs($user)->getJson('/api/v1/vehicle-catalog?q=spark&year=2021')
            ->assertOk()
            ->assertJsonPath('data.0.id', $model->id)
            ->assertJsonPath('data.0.brand', 'Chevrolet');

        $this->actingAs($user)->getJson("/api/v1/vehicle-catalog/{$model->id}")
            ->assertOk()
            ->assertJsonCount($model->specs()->count(), 'data.specs')
            ->assertJsonCount($model->rules()->count(), 'data.rules');

        $response = $this->actingAs($user)->postJson('/api/v1/vehicles', [
            'catalog_model_id' => $model->id,
            'brand' => 'Chevrolet',
            'model' => 'Spark GT',
            'year' => 2021,
            'plate' => 'ABC123',
            'fuel_type' => 'gasoline',
            'volume_unit' => 'gal',
            'current_odometer' => 25000,
        ])->assertCreated();

        $vehicleId = $response->json('data.id');
        $this->assertSame($model->id, $response->json('data.catalog_model_id'));
        $this->assertDatabaseCount('vehicle_specs', $model->specs()->count());
        $this->assertDatabaseCount('maintenance_rules', $model->rules()->count());

        $this->actingAs($user)->getJson("/api/v1/vehicles/{$vehicleId}/specs")
            ->assertOk()
            ->assertJsonCount($model->specs()->count(), 'data');

        $this->actingAs($user)->getJson("/api/v1/vehicles/{$vehicleId}/maintenance-rules")
            ->assertOk()
            ->assertJsonCount($model->rules()->count(), 'data');
    }

    public function test_specs_can_be_customized_and_catalog_reapplied_without_duplicates(): void
    {
        $this->seed(VehicleCatalogSeeder::class);
        $user = User::factory()->create();
        $vehicle = $this->createVehicle($user);
        $model = VehicleCatalogModel::query()->where('model', 'Logan')->firstOrFail();

        $this->actingAs($user)->postJson("/api/v1/vehicles/{$vehicle->id}/catalog", [
            'catalog_model_id' => $model->id,
        ])->assertOk()
            ->assertJsonPath('data.cloned.rules', $model->rules()->count());

        $specCount = $vehicle->specs()->count();
        $ruleCount = $vehicle->maintenanceRules()->count();

        $this->actingAs($user)->postJson("/api/v1/vehicles/{$vehicle->id}/catalog", [
            'catalog_model_id' => $model->id,
        ])->assertOk()
            ->assertJsonPath('data.cloned.specs', 0)
            ->assertJsonPath('data.cloned.rules', 0);

        $this->assertSame($specCount, $vehicle->specs()->count());
        $this->assertSame($ruleCount, $vehicle->maintenanceRules()->count());

        $spec = $vehicle->specs()->firstOrFail();

        $this->actingAs($user)->patchJson("/api/v1/vehicles/{$vehicle->id}/specs/{$spec->id}", [
            'value' => 'Valor personalizado',
        ])->assertOk()
            ->assertJsonPath('data.value', 'Valor personalizado');

        $created = $this->actingAs($user)->postJson("/api/v1/vehicles/{$vehicle->id}/specs", [
            'category' => 'custom',
            'label' => 'Radio',
            'value' => 'Pantalla 9 pulgadas',
        ])->assertCreated();

        $this->actingAs($user)->deleteJson("/api/v1/vehicles/{$vehicle->id}/specs/{$created->json('data.id')}")
            ->assertNoContent();

        $other = User::factory()->create();
        $this->actingAs($other)->getJson("/api/v1/vehicles/{$vehicle->id}/specs")
            ->assertNotFound();
    }

    public function test_prediction_uses_monthly_km_from_fuel_logs_to_estimate_next_service_date(): void
    {
        Carbon::setTestNow('2026-06-15 09:00:00');
        $user = User::factory()->create();
        $vehicle = $this->createVehicle($user, ['current_odometer' => 12000]);

        // 2.000 km in 10 days => 200 km/day => ~6087.5 km/month.
        foreach ([
            ['date' => '2026-06-01', 'odometer' => 1000, 'volume' => 20, 'total_cost' => 320000, 'is_full_tank' => true],
            ['date' => '2026-06-11', 'odometer' => 3000, 'volume' => 20, 'total_cost' => 320000, 'is_full_tank' => true],
        ] as $log) {
            $vehicle->fuelLogs()->create($log);
        }

        $vehicle->maintenanceRules()->create([
            'title' => 'Cambio de aceite',
            'category' => 'oil_filters',
            'interval_km' => 5000,
            'interval_months' => 6,
            'last_done_odometer' => 10000,
            'last_done_date' => '2026-06-01',
        ]);

        $response = $this->actingAs($user)->getJson("/api/v1/vehicles/{$vehicle->id}/prediction")
            ->assertOk()
            ->assertJsonPath('data.monthly_km', '6087.5')
            ->assertJsonPath('data.predictions.0.title', 'Cambio de aceite')
            ->assertJsonPath('data.predictions.0.source', 'km')
            ->assertJsonPath('data.predictions.0.estimated_days', 15)
            ->assertJsonPath('data.predictions.0.estimated_date', '2026-06-30')
            ->assertJsonPath('data.predictions.0.estimated_months', 0.5);

        $this->assertStringContainsString('Al ritmo actual', (string) $response->json('data.predictions.0.message'));
    }

    public function test_checklist_combines_auto_alerts_with_configurable_manual_items(): void
    {
        Carbon::setTestNow('2026-06-15 09:00:00');
        $user = User::factory()->create();
        $vehicle = $this->createVehicle($user, ['current_odometer' => 12000]);

        $vehicle->documents()->create([
            'type' => 'extinguisher',
            'expiry_date' => '2026-06-25',
            'cost' => 45000,
        ]);

        $vehicle->maintenanceLogs()->create([
            'date' => '2026-01-10',
            'odometer' => 1000,
            'type' => 'preventive',
            'category' => 'oil_filters',
            'labor_cost' => 50000,
            'parts_cost' => 120000,
            'total_cost' => 170000,
        ]);

        $vehicle->maintenanceRules()->create([
            'title' => 'Cambio de aceite',
            'category' => 'oil_filters',
            'interval_km' => 5000,
            'interval_months' => 6,
            'last_done_odometer' => 1000,
            'last_done_date' => '2026-01-10',
        ]);

        $vehicle->tireLogs()->create([
            'action' => 'purchase',
            'date' => '2025-01-01',
            'odometer' => 1000,
        ]);

        $response = $this->actingAs($user)->getJson("/api/v1/vehicles/{$vehicle->id}/checklist")
            ->assertOk()
            ->assertJsonPath('data.ready', false);

        $messages = collect($response->json('data.alerts'))->pluck('message')->all();
        $types = collect($response->json('data.alerts'))->pluck('type')->all();

        $this->assertContains('document', $types);
        $this->assertContains('maintenance', $types);
        $this->assertContains('tire_rotation', $types);
        $this->assertContains('oil_level', $types);
        $this->assertTrue(collect($messages)->contains(fn (string $message): bool => str_contains($message, 'Revisar nivel de aceite') && str_contains($message, '11000.00 km')));
        $this->assertCount(5, $response->json('data.manual_items'));

        $this->actingAs($user)->patchJson('/api/v1/settings', [
            'vehicle' => [
                'checklist_items' => ['Refrigerante', 'Kit de carretera'],
                'checklist_oil_km' => 15000,
            ],
        ])->assertOk();

        $this->actingAs($user)->getJson("/api/v1/vehicles/{$vehicle->id}/checklist")
            ->assertOk()
            ->assertJsonCount(2, 'data.manual_items');
    }

    public function test_history_pdf_export_returns_valid_pdf_with_maintenance_and_attachments(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $vehicle = $this->createVehicle($user, ['current_odometer' => 14000]);

        $vehicle->specs()->create([
            'category' => 'oil',
            'label' => 'Aceite de motor',
            'value' => '5W-30 API SN',
        ]);

        $logResponse = $this->actingAs($user)->post("/api/v1/vehicles/{$vehicle->id}/maintenance-logs", [
            'date' => '2026-06-01',
            'odometer' => 13500,
            'type' => 'preventive',
            'category' => 'oil_filters',
            'shop_name' => 'Taller El Rápido',
            'labor_cost' => 60000,
            'notes' => 'Cambio completo con filtro',
            'attachment' => UploadedFile::fake()->create('factura.pdf', 120, 'application/pdf'),
            'items' => [
                ['part_name' => 'Aceite 5W-30', 'brand' => 'Mobil', 'quantity' => 4, 'unit_cost' => 45000, 'warranty_months' => 6],
                ['part_name' => 'Filtro de aceite', 'brand' => 'Fram', 'quantity' => 1, 'unit_cost' => 35000],
            ],
        ], ['Accept' => 'application/json'])->assertCreated();

        $logId = $logResponse->json('data.id');
        $this->assertSame('factura.pdf', $logResponse->json('data.attachment_name'));
        $this->assertNotNull($logResponse->json('data.attachment_path'));

        $vehicle->documents()->create([
            'type' => 'soat',
            'expiry_date' => '2027-01-01',
            'cost' => 450000,
            'file_path' => 'vehicle-documents/soat.pdf',
            'file_name' => 'soat-2027.pdf',
        ]);

        $this->actingAs($user)->get("/api/v1/vehicles/{$vehicle->id}/maintenance-logs/{$logId}/attachment")
            ->assertOk()
            ->assertDownload('factura.pdf');

        $response = $this->actingAs($user)->get("/api/v1/vehicles/{$vehicle->id}/history-pdf")
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->assertStringContainsString('hoja-de-vida-ABC123.pdf', (string) $response->headers->get('Content-Disposition'));

        $content = $response->getContent();
        $this->assertIsString($content);
        $this->assertStringStartsWith('%PDF-1.4', $content);
        $this->assertStringContainsString('HOJA DE VIDA', $content);
        $this->assertStringContainsString('Cambio completo con filtro', $content);
        $this->assertStringContainsString('factura.pdf', $content);
        $this->assertStringContainsString('soat-2027.pdf', $content);
        $this->assertStringEndsWith("%%EOF\n", $content);

        $other = User::factory()->create();
        $this->actingAs($other)->get("/api/v1/vehicles/{$vehicle->id}/history-pdf")
            ->assertNotFound();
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
