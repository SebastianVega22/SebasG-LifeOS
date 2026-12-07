<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_settings_return_defaults(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->getJson('/api/v1/settings')
            ->assertOk()
            ->assertJsonPath('data.currency', 'COP')
            ->assertJsonPath('data.income_cycle', 'monthly')
            ->assertJsonPath('data.debt_strategy', 'snowball')
            ->assertJsonPath('data.points_by_level.0', 10)
            ->assertJsonPath('data.points_by_level.3', 100)
            ->assertJsonPath('data.streak.multiplier', 1.2);
    }

    public function test_user_can_update_settings(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->patchJson('/api/v1/settings', [
            'currency' => 'USD',
            'debt_strategy' => 'avalanche',
            'points_by_level' => [5, 20, 45, 90],
            'streak' => ['multiplier' => 1.5],
        ])
            ->assertOk()
            ->assertJsonPath('data.currency', 'USD')
            ->assertJsonPath('data.debt_strategy', 'avalanche')
            ->assertJsonPath('data.points_by_level.0', 5)
            ->assertJsonPath('data.streak.multiplier', 1.5)
            ->assertJsonPath('data.streak.days', 7);

        $settings = $user->fresh()->settings;

        $this->assertSame('USD', $settings['currency']);
        $this->assertSame('avalanche', $settings['debt_strategy']);
        $this->assertSame(7, $settings['streak']['days']);
    }

    public function test_settings_partial_update_keeps_other_values(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->patchJson('/api/v1/settings', [
            'pocket_budget' => 450000,
        ])->assertOk()->assertJsonPath('data.pocket_budget', 450000);

        $settings = $user->fresh()->settings;

        $this->assertSame('COP', $settings['currency']);
        $this->assertSame('snowball', $settings['debt_strategy']);
    }

    public function test_settings_reject_invalid_values(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->patchJson('/api/v1/settings', [
            'currency' => 'US',
            'debt_strategy' => 'fastest',
            'points_by_level' => [1, 2],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['currency', 'debt_strategy', 'points_by_level']);
    }

    public function test_settings_require_authentication(): void
    {
        $this->getJson('/api/v1/settings')->assertUnauthorized();
    }
}
