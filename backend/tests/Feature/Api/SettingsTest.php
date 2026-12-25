<?php

namespace Tests\Feature\Api;

use App\Enums\DebtStrategy;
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
            ->assertJsonPath('data.language', 'en')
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

    public function test_language_preference_is_validated_and_persisted(): void
    {
        $user = User::factory()->create();

        foreach (['en', 'es', 'pt'] as $language) {
            $this->actingAs($user)->patchJson('/api/v1/settings', [
                'language' => $language,
            ])
                ->assertOk()
                ->assertJsonPath('data.language', $language);
        }

        $this->assertSame('pt', $user->fresh()->settings['language']);

        $this->actingAs($user)->patchJson('/api/v1/settings', [
            'language' => 'fr',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['language']);
    }

    public function test_settings_require_authentication(): void
    {
        $this->getJson('/api/v1/settings')->assertUnauthorized();
    }

    public function test_all_five_debt_strategies_are_accepted(): void
    {
        $user = User::factory()->create();

        foreach (DebtStrategy::values() as $strategy) {
            $this->actingAs($user)->patchJson('/api/v1/settings', [
                'debt_strategy' => $strategy,
            ])
                ->assertOk()
                ->assertJsonPath('data.debt_strategy', $strategy);
        }
    }

    public function test_debt_engine_is_configurable_and_validated(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->patchJson('/api/v1/settings', [
            'debt_engine' => [
                'consolidation_threshold_ea' => 24,
                'consolidation_rate_ea' => 17.5,
                'max_projection_months' => 720,
            ],
        ])
            ->assertOk()
            ->assertJsonPath('data.debt_engine.consolidation_threshold_ea', 24)
            ->assertJsonPath('data.debt_engine.max_projection_months', 720);

        $this->actingAs($user)->patchJson('/api/v1/settings', [
            'debt_engine' => ['max_projection_months' => 5000],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['debt_engine.max_projection_months']);
    }
}
