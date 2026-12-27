<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminUsersTest extends TestCase
{
    use RefreshDatabase;

    private function stateful(): static
    {
        return $this->withHeader('Referer', 'http://localhost:5173');
    }

    private function superAdmin(): User
    {
        return User::factory()->superAdmin()->create([
            'name' => 'Root Admin',
            'email' => 'admin@example.com',
            'password' => 'password123',
        ]);
    }

    public function test_guests_and_regular_users_cannot_access_admin_endpoints(): void
    {
        $this->getJson('/api/v1/admin/users')->assertUnauthorized();

        $user = User::factory()->create();

        $this->actingAs($user)->getJson('/api/v1/admin/users')->assertForbidden();
        $this->actingAs($user)->postJson('/api/v1/admin/users', [])->assertForbidden();
        $this->actingAs($user)->deleteJson("/api/v1/admin/users/{$user->id}")->assertForbidden();
    }

    public function test_super_admin_can_list_and_search_users(): void
    {
        $admin = $this->superAdmin();
        User::factory()->create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']);

        $this->actingAs($admin)
            ->getJson('/api/v1/admin/users')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.role', 'user');

        $this->actingAs($admin)
            ->getJson('/api/v1/admin/users?search=ada')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.email', 'ada@example.com');
    }

    public function test_super_admin_can_create_a_user(): void
    {
        $admin = $this->superAdmin();

        $this->actingAs($admin)->postJson('/api/v1/admin/users', [
            'name' => 'Grace Hopper',
            'email' => 'grace@example.com',
            'password' => 'secret-password',
            'role' => 'user',
        ])
            ->assertCreated()
            ->assertJsonPath('data.email', 'grace@example.com')
            ->assertJsonPath('data.role', 'user')
            ->assertJsonPath('data.is_active', true);

        $this->assertDatabaseHas('users', [
            'email' => 'grace@example.com',
            'role' => 'user',
        ]);
    }

    public function test_super_admin_can_update_a_user(): void
    {
        $admin = $this->superAdmin();
        $user = User::factory()->create();

        $this->actingAs($admin)->patchJson("/api/v1/admin/users/{$user->id}", [
            'name' => 'Updated Name',
            'role' => 'super_admin',
        ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Updated Name')
            ->assertJsonPath('data.role', 'super_admin');
    }

    public function test_reset_password_revokes_tokens_and_sets_the_new_password(): void
    {
        $admin = $this->superAdmin();
        $user = User::factory()->create(['password' => 'old-password']);
        $user->createToken('test');

        $response = $this->actingAs($admin)
            ->postJson("/api/v1/admin/users/{$user->id}/reset-password", [
                'password' => 'new-password-123',
            ])
            ->assertOk()
            ->assertJsonPath('data.password', 'new-password-123')
            ->assertJsonPath('data.generated', false);

        $this->assertTrue(Hash::check('new-password-123', $user->fresh()->password));
        $this->assertSame(0, $user->tokens()->count());

        $this->stateful()->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'old-password',
        ])->assertUnprocessable();
    }

    public function test_reset_password_generates_a_temporary_password_when_omitted(): void
    {
        $admin = $this->superAdmin();
        $user = User::factory()->create();

        $response = $this->actingAs($admin)
            ->postJson("/api/v1/admin/users/{$user->id}/reset-password")
            ->assertOk()
            ->assertJsonPath('data.generated', true);

        $password = $response->json('data.password');
        $this->assertIsString($password);
        $this->assertGreaterThanOrEqual(8, strlen($password));
        $this->assertTrue(Hash::check($password, $user->fresh()->password));
    }

    public function test_super_admin_can_toggle_a_user_but_not_themselves(): void
    {
        $admin = $this->superAdmin();
        $user = User::factory()->create();

        $this->actingAs($admin)
            ->postJson("/api/v1/admin/users/{$user->id}/toggle-active")
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        $this->actingAs($admin)
            ->postJson("/api/v1/admin/users/{$admin->id}/toggle-active")
            ->assertUnprocessable();

        $this->assertTrue($admin->fresh()->is_active);
    }

    public function test_inactive_users_cannot_log_in(): void
    {
        $user = User::factory()->inactive()->create(['password' => 'password123']);

        $this->stateful()->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'password123',
        ])->assertUnprocessable()->assertJsonValidationErrors(['email']);
    }

    public function test_super_admin_can_delete_a_user_but_not_self_or_last_super_admin(): void
    {
        $admin = $this->superAdmin();
        $user = User::factory()->create();

        $this->actingAs($admin)
            ->deleteJson("/api/v1/admin/users/{$user->id}")
            ->assertNoContent();

        $this->assertDatabaseMissing('users', ['id' => $user->id]);

        $this->actingAs($admin)
            ->deleteJson("/api/v1/admin/users/{$admin->id}")
            ->assertUnprocessable();

        $otherAdmin = User::factory()->superAdmin()->create();
        $this->actingAs($admin)
            ->deleteJson("/api/v1/admin/users/{$otherAdmin->id}")
            ->assertNoContent();

        $this->actingAs($admin->fresh())
            ->patchJson("/api/v1/admin/users/{$admin->id}", ['role' => 'user'])
            ->assertUnprocessable();
    }

    public function test_register_never_accepts_a_privileged_role(): void
    {
        $this->stateful()->postJson('/api/v1/auth/register', [
            'name' => 'Regular User',
            'email' => 'regular@example.com',
            'password' => 'secret-password',
            'password_confirmation' => 'secret-password',
            'accept_terms' => true,
            'modules' => ['finance', 'auto', 'calendar'],
            'role' => 'super_admin',
        ])->assertCreated()
            ->assertJsonPath('data.role', 'user');

        $this->assertDatabaseHas('users', [
            'email' => 'regular@example.com',
            'role' => 'user',
        ]);
    }
}
