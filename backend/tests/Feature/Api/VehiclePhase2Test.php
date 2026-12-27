<?php

namespace Tests\Feature\Api;

use App\Models\User;
use App\Models\Vehicle;
use App\Services\VehicleAlertService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class VehiclePhase2Test extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_legal_document_crud_with_file_and_expiry_status(): void
    {
        Storage::fake('local');
        Carbon::setTestNow('2026-06-01 09:00:00');
        $user = User::factory()->create();
        $vehicle = $this->createVehicle($user);
        $file = UploadedFile::fake()->create('soat.pdf', 120, 'application/pdf');

        $created = $this->actingAs($user)->post("/api/v1/vehicles/{$vehicle->id}/documents", [
            'type' => 'soat',
            'issue_date' => '2026-06-01',
            'expiry_date' => '2026-06-20',
            'cost' => 450000,
            'notes' => 'Póliza anual',
            'file' => $file,
        ], ['Accept' => 'application/json']);

        $created->assertCreated()
            ->assertJsonPath('data.type', 'soat')
            ->assertJsonPath('data.cost', '450000.00')
            ->assertJsonPath('data.has_file', true)
            ->assertJsonPath('data.days_remaining', 19)
            ->assertJsonPath('data.status', 'due')
            ->assertJsonPath('data.color', 'yellow');

        $documentId = $created->json('data.id');

        $this->actingAs($user)->getJson("/api/v1/vehicles/{$vehicle->id}/documents")
            ->assertOk()
            ->assertJsonPath('data.0.has_file', true);

        $this->actingAs($user)->get("/api/v1/vehicles/{$vehicle->id}/documents/{$documentId}/file")
            ->assertOk()
            ->assertDownload('soat.pdf');

        $this->actingAs($user)->patchJson("/api/v1/vehicles/{$vehicle->id}/documents/{$documentId}", [
            'expiry_date' => '2026-05-20',
        ])->assertOk()
            ->assertJsonPath('data.status', 'expired')
            ->assertJsonPath('data.color', 'red');

        $other = User::factory()->create();
        $this->actingAs($other)->getJson("/api/v1/vehicles/{$vehicle->id}/documents")
            ->assertNotFound();

        $this->actingAs($user)->deleteJson("/api/v1/vehicles/{$vehicle->id}/documents/{$documentId}")
            ->assertNoContent();

        $this->assertDatabaseCount('vehicle_documents', 0);
    }

    public function test_tire_logs_track_rotation_reminder(): void
    {
        $user = User::factory()->create();
        $vehicle = $this->createVehicle($user, ['current_odometer' => 12000]);

        $this->actingAs($user)->postJson("/api/v1/vehicles/{$vehicle->id}/tire-logs", [
            'brand' => 'Michelin',
            'reference' => 'Energy XM2',
            'size' => '185/60R15',
            'action' => 'purchase',
            'date' => '2026-01-10',
            'odometer' => 5000,
            'cost' => 1800000,
        ])->assertCreated()
            ->assertJsonPath('data.action', 'purchase')
            ->assertJsonPath('data.cost', '1800000.00');

        $this->actingAs($user)->getJson("/api/v1/vehicles/{$vehicle->id}/tire-logs")
            ->assertOk()
            ->assertJsonPath('data.status.current_tires.brand', 'Michelin')
            ->assertJsonPath('data.status.rotation.km_since', '7000.00')
            ->assertJsonPath('data.status.rotation.km_remaining', '3000.00')
            ->assertJsonPath('data.status.rotation.needs_rotation', false);

        $vehicle->update(['current_odometer' => 16000]);

        $this->actingAs($user)->getJson("/api/v1/vehicles/{$vehicle->id}/tire-logs")
            ->assertOk()
            ->assertJsonPath('data.status.rotation.needs_rotation', true);

        $this->actingAs($user)->postJson("/api/v1/vehicles/{$vehicle->id}/tire-logs", [
            'action' => 'rotation',
            'date' => '2026-06-01',
            'odometer' => 16000,
        ])->assertCreated();

        $this->actingAs($user)->getJson("/api/v1/vehicles/{$vehicle->id}/tire-logs")
            ->assertOk()
            ->assertJsonPath('data.status.rotation.needs_rotation', false)
            ->assertJsonPath('data.status.rotation.km_since', '0.00');
    }

    public function test_alert_scan_creates_legal_maintenance_tire_and_reminder_alerts_without_duplicates(): void
    {
        Carbon::setTestNow('2026-06-20 09:00:00');
        $user = User::factory()->create();
        $vehicle = $this->createVehicle($user, ['current_odometer' => 14000]);

        $vehicle->documents()->create([
            'type' => 'soat',
            'expiry_date' => '2026-07-10',
            'cost' => 450000,
        ]);

        $vehicle->maintenanceRules()->create([
            'title' => 'Cambio de aceite',
            'category' => 'oil_filters',
            'interval_km' => 5000,
            'last_done_odometer' => 8000,
            'last_done_date' => '2026-01-01',
        ]);

        $vehicle->tireLogs()->create([
            'action' => 'purchase',
            'date' => '2026-01-01',
            'odometer' => 3000,
        ]);

        $vehicle->fuelLogs()->create([
            'date' => '2026-05-01',
            'odometer' => 10000,
            'volume' => 10,
            'total_cost' => 160000,
            'is_full_tank' => true,
        ]);

        $service = app(VehicleAlertService::class);
        $firstRun = $service->scanVehicle($vehicle);
        $secondRun = $service->scanVehicle($vehicle);

        $this->assertGreaterThanOrEqual(4, $firstRun);
        $this->assertSame(0, $secondRun);

        $types = $user->notifications()->get()->map(fn ($notification): string => $notification->data['type'])->all();
        $this->assertContains('legal_expiry', $types);
        $this->assertContains('maintenance_due', $types);
        $this->assertContains('tire_rotation', $types);
        $this->assertContains('odometer_reminder', $types);

        $vehicle->fuelLogs()->create([
            'date' => '2026-06-15',
            'odometer' => 12000,
            'volume' => 8,
            'total_cost' => 128000,
            'is_full_tank' => true,
        ]);

        Carbon::setTestNow('2026-07-01 09:00:00');
        $thirdRun = $service->scanVehicle($vehicle);
        $this->assertGreaterThanOrEqual(1, $thirdRun);
        $this->assertContains(
            'monthly_summary',
            $user->notifications()->get()->map(fn ($notification): string => $notification->data['type'])->all(),
        );
    }

    public function test_consumption_anomaly_triggers_when_efficiency_drops_more_than_threshold(): void
    {
        Carbon::setTestNow('2026-06-15 09:00:00');
        $user = User::factory()->create();
        $vehicle = $this->createVehicle($user);

        foreach ([
            ['date' => '2026-06-01', 'odometer' => 1000, 'volume' => 10, 'total_cost' => 160000, 'is_full_tank' => true],
            ['date' => '2026-06-05', 'odometer' => 1300, 'volume' => 10, 'total_cost' => 160000, 'is_full_tank' => true],
            ['date' => '2026-06-10', 'odometer' => 1600, 'volume' => 13, 'total_cost' => 208000, 'is_full_tank' => true],
        ] as $log) {
            $vehicle->fuelLogs()->create($log);
        }

        app(VehicleAlertService::class)->scanVehicle($vehicle);

        $types = $user->notifications()->get()->map(fn ($notification): string => $notification->data['type'])->all();
        $this->assertContains('consumption_anomaly', $types);
    }

    public function test_notifications_endpoint_lists_and_marks_alerts_as_read(): void
    {
        $user = User::factory()->create();
        $user->notify(new \App\Notifications\VehicleAlertNotification([
            'fingerprint' => 'test:1',
            'type' => 'tire_rotation',
            'severity' => 'warning',
            'title' => 'Rotación',
            'message' => 'Toca rotar llantas',
            'vehicle_id' => 1,
            'vehicle_label' => 'Chevrolet Spark ABC123',
        ]));

        $response = $this->actingAs($user)->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.read_at', null);

        $id = $response->json('data.0.id');

        $this->actingAs($user)->postJson("/api/v1/notifications/{$id}/read")
            ->assertOk();

        $this->assertNotNull($user->notifications()->first()->read_at);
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
