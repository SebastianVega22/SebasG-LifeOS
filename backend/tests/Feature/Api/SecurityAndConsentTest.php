<?php

namespace Tests\Feature\Api;

use App\Enums\UserRole;
use App\Models\User;
use App\Models\Vehicle;
use App\Notifications\ResetPasswordNotification;
use App\Notifications\VehicleAlertNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SecurityAndConsentTest extends TestCase
{
    use RefreshDatabase;

    public function test_register_requires_explicit_terms_and_privacy_consent_and_records_it(): void
    {
        $this->withHeader('Referer', 'http://localhost:5174')
            ->postJson('/api/v1/auth/register', [
                'name' => 'Ada Lovelace',
                'email' => 'ada@example.com',
                'password' => 'secret-password',
                'password_confirmation' => 'secret-password',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['accept_terms']);

        $this->assertDatabaseMissing('users', ['email' => 'ada@example.com']);

        $this->withHeader('Referer', 'http://localhost:5174')
            ->postJson('/api/v1/auth/register', [
                'name' => 'Ada Lovelace',
                'email' => 'ada@example.com',
                'password' => 'secret-password',
                'password_confirmation' => 'secret-password',
                'accept_terms' => true,
            'modules' => ['finance', 'auto', 'calendar'],
            ])
            ->assertCreated();

        $user = User::query()->where('email', 'ada@example.com')->firstOrFail();
        $this->assertNotNull($user->terms_accepted_at);
        $this->assertNotNull($user->privacy_policy_accepted_at);
        $this->assertSame(config('legal.version'), $user->legal_version);
    }

    public function test_login_is_locked_after_five_failed_attempts(): void
    {
        $user = User::factory()->create(['password' => 'password123']);

        for ($i = 0; $i < 5; $i++) {
            $this->withHeader('Referer', 'http://localhost:5174')
                ->postJson('/api/v1/auth/login', [
                    'email' => $user->email,
                    'password' => 'wrong-password',
                ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['email']);
        }

        $this->withHeader('Referer', 'http://localhost:5174')
            ->postJson('/api/v1/auth/login', [
                'email' => $user->email,
                'password' => 'wrong-password',
            ])
            ->assertStatus(429)
            ->assertHeader('Retry-After');

        // A different email is not affected by this account's lock.
        $other = User::factory()->create(['password' => 'password123']);
        $this->withHeader('Referer', 'http://localhost:5174')
            ->postJson('/api/v1/auth/login', [
                'email' => $other->email,
                'password' => 'password123',
            ])
            ->assertOk();
    }

    public function test_register_is_rate_limited_by_ip(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->withHeader('Referer', 'http://localhost:5174')
                ->postJson('/api/v1/auth/register', [])
                ->assertUnprocessable();
        }

        $this->withHeader('Referer', 'http://localhost:5174')
            ->postJson('/api/v1/auth/register', [])
            ->assertStatus(429);
    }

    public function test_password_reset_flow_uses_reset_notification_and_revokes_sessions_and_tokens(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'reset@example.com', 'password' => 'old-password']);
        $user->createToken('test-device');
        DB::table('sessions')->insert([
            'id' => 'session-reset-test',
            'user_id' => $user->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'PHPUnit',
            'payload' => 'payload',
            'last_activity' => time(),
        ]);

        $this->withHeader('Referer', 'http://localhost:5174')
            ->postJson('/api/v1/auth/forgot-password', ['email' => 'unknown@example.com'])
            ->assertOk()
            ->assertJsonPath('message', 'Si el correo está registrado, recibirás un enlace para restablecer tu contraseña.');

        Notification::assertNothingSentTo($user);

        $this->withHeader('Referer', 'http://localhost:5174')
            ->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])
            ->assertOk()
            ->assertJsonPath('message', 'Si el correo está registrado, recibirás un enlace para restablecer tu contraseña.');

        $token = null;
        Notification::assertSentTo($user, ResetPasswordNotification::class, function (ResetPasswordNotification $notification) use (&$token): bool {
            $token = $notification->token;

            return true;
        });
        $this->assertIsString($token);
        $mail = (new ResetPasswordNotification($token))->toMail($user);
        $this->assertStringContainsString('VeyraLife', (string) $mail->subject);
        $this->assertStringContainsString('/reset-password?token=', (string) data_get($mail->actionUrl, 'url', $mail->actionUrl));

        $this->withHeader('Referer', 'http://localhost:5174')
            ->postJson('/api/v1/auth/reset-password', [
                'token' => 'invalid-token',
                'email' => $user->email,
                'password' => 'new-password',
                'password_confirmation' => 'new-password',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);

        $this->withHeader('Referer', 'http://localhost:5174')
            ->postJson('/api/v1/auth/reset-password', [
                'token' => $token,
                'email' => $user->email,
                'password' => 'new-password',
                'password_confirmation' => 'new-password',
            ])
            ->assertOk()
            ->assertJsonPath('message', 'Tu contraseña se actualizó correctamente.');

        $user->refresh();
        $this->assertTrue(Hash::check('new-password', (string) $user->password));
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
        $this->assertDatabaseMissing('sessions', ['id' => 'session-reset-test']);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_password_reset_endpoints_are_rate_limited(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->withHeader('Referer', 'http://localhost:5174')
                ->postJson('/api/v1/auth/forgot-password', ['email' => 'nobody@example.com'])
                ->assertOk();
        }

        $this->withHeader('Referer', 'http://localhost:5174')
            ->postJson('/api/v1/auth/forgot-password', ['email' => 'nobody@example.com'])
            ->assertStatus(429);
    }

    public function test_user_can_delete_their_account_and_all_data_files_are_removed(): void
    {
        Storage::fake('local');
        $user = User::factory()->create(['password' => 'password123']);
        $other = User::factory()->create(['email' => 'other@example.com']);
        $vehicle = $this->createVehicle($user);
        $otherVehicle = $this->createVehicle($other, ['plate' => 'ZZZ999']);

        $document = $vehicle->documents()->create([
            'type' => 'soat',
            'expiry_date' => '2027-01-01',
            'cost' => 450000,
            'file_path' => "vehicle-documents/{$vehicle->id}/soat.pdf",
            'file_name' => 'soat.pdf',
        ]);
        Storage::disk('local')->put($document->file_path, 'soat-bytes');

        $log = $vehicle->maintenanceLogs()->create([
            'date' => '2026-12-01',
            'odometer' => 10000,
            'type' => 'preventive',
            'category' => 'oil_filters',
            'labor_cost' => 0,
            'parts_cost' => 0,
            'total_cost' => 0,
            'attachment_path' => "vehicle-maintenance/{$vehicle->id}/factura.pdf",
            'attachment_name' => 'factura.pdf',
        ]);
        Storage::disk('local')->put($log->attachment_path, 'factura-bytes');

        $otherVehicle->documents()->create([
            'type' => 'soat',
            'expiry_date' => '2027-01-01',
            'cost' => 450000,
            'file_path' => "vehicle-documents/{$otherVehicle->id}/other.pdf",
            'file_name' => 'other.pdf',
        ]);
        Storage::disk('local')->put("vehicle-documents/{$otherVehicle->id}/other.pdf", 'other-bytes');

        $user->notify(new VehicleAlertNotification([
            'fingerprint' => 'delete-test',
            'type' => 'legal_expiry',
            'severity' => 'warning',
            'title' => 'Alerta',
            'message' => 'Mensaje',
            'vehicle_id' => $vehicle->id,
            'vehicle_label' => 'Chevrolet Spark ABC123',
        ]));
        $user->createToken('device');
        DB::table('sessions')->insert([
            'id' => 'session-delete-test',
            'user_id' => $user->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'PHPUnit',
            'payload' => 'payload',
            'last_activity' => time(),
        ]);
        DB::table('password_reset_tokens')->insert([
            'email' => $user->email,
            'token' => 'hashed-token',
            'created_at' => now(),
        ]);

        $this->actingAs($user)->withHeader('Referer', 'http://localhost:5174')
            ->deleteJson('/api/v1/auth/account', [
                'password' => 'wrong-password',
                'confirm_delete' => true,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);

        $this->actingAs($user)->withHeader('Referer', 'http://localhost:5174')
            ->deleteJson('/api/v1/auth/account', [
                'password' => 'password123',
                'confirm_delete' => false,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['confirm_delete']);

        $this->actingAs($user)->withHeader('Referer', 'http://localhost:5174')
            ->deleteJson('/api/v1/auth/account', [
                'password' => 'password123',
                'confirm_delete' => true,
            ])
            ->assertNoContent();

        $this->assertDatabaseMissing('users', ['id' => $user->id]);
        $this->assertDatabaseMissing('vehicles', ['id' => $vehicle->id]);
        $this->assertDatabaseMissing('notifications', ['notifiable_id' => $user->id]);
        $this->assertDatabaseMissing('sessions', ['id' => 'session-delete-test']);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
        $this->assertDatabaseCount('personal_access_tokens', 0);

        $this->assertFalse(Storage::disk('local')->exists($document->file_path));
        $this->assertFalse(Storage::disk('local')->exists($log->attachment_path));
        $this->assertFalse(Storage::disk('local')->directoryExists("vehicle-documents/{$vehicle->id}"));
        $this->assertFalse(Storage::disk('local')->directoryExists("vehicle-maintenance/{$vehicle->id}"));

        $this->assertDatabaseHas('users', ['id' => $other->id]);
        $this->assertTrue(Storage::disk('local')->exists("vehicle-documents/{$otherVehicle->id}/other.pdf"));
        $this->assertGuest('web');
    }

    public function test_admin_delete_uses_account_deletion_service_to_remove_files(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
        $target = User::factory()->create();
        $vehicle = $this->createVehicle($target);
        $path = "vehicle-documents/{$vehicle->id}/doc.pdf";
        Storage::disk('local')->put($path, 'bytes');
        $vehicle->documents()->create([
            'type' => 'soat',
            'expiry_date' => '2027-01-01',
            'cost' => 1000,
            'file_path' => $path,
            'file_name' => 'doc.pdf',
        ]);

        $this->actingAs($admin)->deleteJson("/api/v1/admin/users/{$target->id}")
            ->assertNoContent();

        $this->assertDatabaseMissing('users', ['id' => $target->id]);
        $this->assertFalse(Storage::disk('local')->exists($path));
    }

    public function test_maintenance_attachment_path_cannot_be_supplied_by_the_client(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $vehicle = $this->createVehicle($user);
        $existingPath = "vehicle-maintenance/{$vehicle->id}/existing.pdf";
        Storage::disk('local')->put($existingPath, 'existing-bytes');

        $log = $vehicle->maintenanceLogs()->create([
            'date' => '2026-12-01',
            'odometer' => 1000,
            'type' => 'preventive',
            'category' => 'oil_filters',
            'labor_cost' => 0,
            'parts_cost' => 0,
            'total_cost' => 0,
            'attachment_path' => $existingPath,
            'attachment_name' => 'existing.pdf',
        ]);

        $created = $this->actingAs($user)->postJson("/api/v1/vehicles/{$vehicle->id}/maintenance-logs", [
            'date' => '2026-12-02',
            'odometer' => 1100,
            'type' => 'preventive',
            'category' => 'oils_filters',
            'attachment_path' => '/etc/passwd',
            'attachment_name' => 'passwd',
        ]);

        // Invalid category value is rejected, and a valid payload ignores the client path fields.
        $created->assertUnprocessable();

        $valid = $this->actingAs($user)->postJson("/api/v1/vehicles/{$vehicle->id}/maintenance-logs", [
            'date' => '2026-12-02',
            'odometer' => 1100,
            'type' => 'preventive',
            'category' => 'oil_filters',
            'attachment_path' => '/etc/passwd',
            'attachment_name' => 'passwd',
        ])->assertCreated();

        $this->assertNull($valid->json('data.attachment_path'));

        $this->actingAs($user)->patchJson("/api/v1/vehicles/{$vehicle->id}/maintenance-logs/{$log->id}", [
            'attachment_path' => "vehicle-maintenance/{$vehicle->id}/hacked.pdf",
            'attachment_name' => 'hacked.pdf',
        ])->assertOk();

        $log->refresh();
        $this->assertSame($existingPath, $log->attachment_path);
        $this->assertSame('existing.pdf', $log->attachment_name);
        $this->assertTrue(Storage::disk('local')->exists($existingPath));
    }

    public function test_api_responses_include_security_headers_and_restricted_cors(): void
    {
        $this->withHeaders([
            'Origin' => 'http://localhost:5174',
            'X-Forwarded-Proto' => 'https',
        ])->getJson('/api/v1/health')
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=()')
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains')
            ->assertHeader('Access-Control-Allow-Origin', 'http://localhost:5174')
            ->assertHeader('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'");

        $this->withHeaders([
            'Origin' => 'https://evil.example.com',
        ])->getJson('/api/v1/health')
            ->assertOk()
            ->assertHeaderMissing('Access-Control-Allow-Origin');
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
