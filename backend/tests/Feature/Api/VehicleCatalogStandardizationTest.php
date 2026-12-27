<?php

namespace Tests\Feature\Api;

use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleCatalogModel;
use Database\Seeders\VehicleCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VehicleCatalogStandardizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_catalog_seeder_includes_expanded_models_and_verified_renault_entries(): void
    {
        $this->seed(VehicleCatalogSeeder::class);

        $this->assertDatabaseCount('vehicle_catalog_models', 21);
        $this->assertDatabaseHas('vehicle_catalog_models', [
            'brand' => 'Renault',
            'model' => 'Duster Dynamique 2.0',
            'year_from' => 2013,
            'year_to' => 2021,
            'engine_displacement' => 1998,
            'fuel_type' => 'gasoline',
            'tank_capacity' => 50,
        ]);
        $this->assertDatabaseHas('vehicle_catalog_models', [
            'brand' => 'Renault',
            'model' => 'Mégane II 1.6 16V',
            'year_from' => 2004,
            'year_to' => 2010,
            'engine_displacement' => 1598,
            'fuel_type' => 'gasoline',
            'tank_capacity' => 60,
        ]);
        $this->assertDatabaseHas('vehicle_catalog_models', [
            'brand' => 'Toyota',
            'model' => 'Corolla 1.8 / 2.0',
            'year_from' => 2015,
            'year_to' => 2024,
            'engine_displacement' => 1798,
        ]);
        $this->assertDatabaseHas('vehicle_catalog_models', [
            'brand' => 'Volkswagen',
            'model' => 'Gol / Voyage 1.6',
            'engine_displacement' => 1598,
            'tank_capacity' => 55,
        ]);

        $duster = VehicleCatalogModel::query()->where('model', 'Duster Dynamique 2.0')->firstOrFail();
        $this->assertCount(7, $duster->specs);
        $this->assertCount(6, $duster->rules);
        $this->assertDatabaseHas('vehicle_catalog_specs', [
            'catalog_model_id' => $duster->id,
            'category' => 'timing_belt',
            'recommended_value' => 'OEM 130C13130R (correa 126 dientes x 270 mm)',
        ]);
        $this->assertDatabaseHas('vehicle_catalog_rules', [
            'catalog_model_id' => $duster->id,
            'title' => 'Kit de distribución',
            'interval_km' => 90000,
            'interval_months' => 48,
        ]);

        $megane = VehicleCatalogModel::query()->where('model', 'Mégane II 1.6 16V')->firstOrFail();
        $this->assertCount(7, $megane->specs);
        $this->assertCount(6, $megane->rules);
        $this->assertDatabaseHas('vehicle_catalog_rules', [
            'catalog_model_id' => $megane->id,
            'title' => 'Líquido de frenos y refrigerante',
            'interval_km' => 40000,
            'interval_months' => 24,
        ]);

        // Re-seeding is idempotent and does not duplicate catalog rows.
        $this->seed(VehicleCatalogSeeder::class);
        $this->assertDatabaseCount('vehicle_catalog_models', 21);
        $this->assertCount(7, $duster->refresh()->specs);
        $this->assertCount(6, $megane->refresh()->rules);
    }

    public function test_catalog_api_exposes_engine_displacement_and_tank_capacity_in_both_units(): void
    {
        $this->seed(VehicleCatalogSeeder::class);
        $user = User::factory()->create();

        $this->actingAs($user)->getJson('/api/v1/vehicle-catalog?brand=Renault&year=2016')
            ->assertOk()
            ->assertJsonFragment([
                'brand' => 'Renault',
                'model' => 'Duster Dynamique 2.0',
                'year_from' => 2013,
                'year_to' => 2021,
                'engine_displacement' => 1998,
                'tank_capacity' => '50.00',
                'tank_capacity_liters' => '50.00',
                'tank_capacity_gallons' => '13.2',
                'specs_count' => 7,
                'rules_count' => 6,
            ]);

        $this->actingAs($user)->getJson('/api/v1/vehicle-catalog?brand=Renault&year=2008')
            ->assertOk()
            ->assertJsonFragment([
                'model' => 'Mégane II 1.6 16V',
                'engine_displacement' => 1598,
                'tank_capacity' => '60.00',
                'tank_capacity_gallons' => '15.8',
            ]);
    }

    public function test_vehicle_brand_model_plate_vin_and_engine_number_are_normalized_on_store_and_update(): void
    {
        $this->seed(VehicleCatalogSeeder::class);
        $user = User::factory()->create();
        $duster = VehicleCatalogModel::query()->where('model', 'Duster Dynamique 2.0')->firstOrFail();

        $created = $this->actingAs($user)->postJson('/api/v1/vehicles', [
            'catalog_model_id' => $duster->id,
            'brand' => '  renault ',
            'model' => '  duster dynamique 2.0 ',
            'year' => 2016,
            'plate' => 'abc-123',
            'vin' => ' 1hg cm826 ',
            'engine_number' => ' f4r 123 ',
            'fuel_type' => 'gasoline',
            'volume_unit' => 'l',
            'current_odometer' => 0,
        ])->assertCreated()
            ->assertJsonPath('data.brand', 'Renault')
            ->assertJsonPath('data.model', 'Duster Dynamique 2.0')
            ->assertJsonPath('data.plate', 'ABC123')
            ->assertJsonPath('data.vin', '1HGCM826')
            ->assertJsonPath('data.engine_number', 'F4R123')
            ->assertJsonPath('data.catalog_model_id', $duster->id);

        $vehicleId = $created->json('data.id');
        $this->assertDatabaseCount('vehicle_specs', 7);
        $this->assertDatabaseCount('maintenance_rules', 6);

        $manual = $this->actingAs($user)->postJson('/api/v1/vehicles', [
            'brand' => '  RENAULT ',
            'model' => '  sandero ',
            'year' => 2020,
            'plate' => 'xyz 987',
            'vin' => ' 8aj ab1 ',
            'engine_number' => ' k4m 456 ',
            'fuel_type' => 'gasoline',
            'current_odometer' => 0,
        ])->assertCreated()
            ->assertJsonPath('data.brand', 'Renault')
            ->assertJsonPath('data.model', 'Sandero')
            ->assertJsonPath('data.plate', 'XYZ987')
            ->assertJsonPath('data.vin', '8AJAB1')
            ->assertJsonPath('data.engine_number', 'K4M456');

        $manualId = $manual->json('data.id');

        $this->actingAs($user)->patchJson("/api/v1/vehicles/{$vehicleId}", [
            'brand' => '  RENAULT ',
            'model' => '  duster dynamique 2.0 ',
            'vin' => ' new vin ',
            'engine_number' => ' new engine ',
            'plate' => 'zzz-000',
        ])->assertOk()
            ->assertJsonPath('data.brand', 'Renault')
            ->assertJsonPath('data.model', 'Duster Dynamique 2.0')
            ->assertJsonPath('data.vin', 'NEWVIN')
            ->assertJsonPath('data.engine_number', 'NEWENGINE')
            ->assertJsonPath('data.plate', 'ZZZ000');

        $this->actingAs($user)->patchJson("/api/v1/vehicles/{$manualId}", [
            'catalog_model_id' => $duster->id,
            'vin' => ' 9xx yy1 ',
        ])->assertOk()
            ->assertJsonPath('data.brand', 'Renault')
            ->assertJsonPath('data.model', 'Duster Dynamique 2.0')
            ->assertJsonPath('data.vin', '9XXYY1');

        $this->assertInstanceOf(Vehicle::class, $user->vehicles()->findOrFail($vehicleId));
    }
}
