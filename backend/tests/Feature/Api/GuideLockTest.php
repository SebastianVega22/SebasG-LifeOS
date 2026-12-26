<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GuideLockTest extends TestCase
{
    use RefreshDatabase;

    public function test_guide_endpoints_are_locked_when_profile_is_already_loaded(): void
    {
        $user = User::factory()->create();
        $user->financialAccounts()->create([
            'name' => 'Cuenta Nomina',
            'type' => 'checking',
            'balance' => '1000000.00',
            'is_active' => true,
        ]);
        $analysis = $user->aiAnalyses()->create([
            'raw_story' => 'Guide test',
            'summary_message' => 'Resumen',
            'recommended_method' => 'avalanche',
            'method_reason' => 'Razón',
            'first_action' => 'Acción',
            'extracted_payload' => ['profile' => [], 'metrics' => []],
            'is_applied' => false,
        ]);

        $this->actingAs($user)
            ->postJson('/api/v1/ai/guide/extract', [
                'section' => 'income',
                'text' => 'Soy desarrollador y gano 4.200.000.',
            ])
            ->assertStatus(409)
            ->assertJsonPath(
                'message',
                'The initial Guide is locked because your financial profile is already loaded.',
            );

        $this->actingAs($user)
            ->postJson('/api/v1/ai/guide/recommend', [
                'profile' => [
                    'occupation' => 'Desarrollador',
                    'monthly_income' => 4200000,
                    'extraordinary_income' => 0,
                    'fixed_expenses' => [],
                    'accounts' => [],
                    'debts' => [],
                ],
            ])
            ->assertStatus(409);

        $this->actingAs($user)
            ->postJson('/api/v1/ai/onboarding/commit', [
                'analysis_id' => $analysis->id,
                'profile' => [
                    'occupation' => 'Desarrollador',
                    'monthly_income' => 4200000,
                    'extraordinary_income' => 0,
                    'fixed_expenses' => [],
                    'accounts' => [['name' => 'Otra Cuenta', 'type' => 'savings', 'balance' => 500000]],
                    'debts' => [],
                ],
            ])
            ->assertStatus(409);

        $this->assertFalse((bool) $analysis->fresh()->is_applied);
        $this->assertDatabaseMissing('financial_accounts', [
            'user_id' => $user->id,
            'name' => 'Otra Cuenta',
        ]);
    }

    public function test_new_user_can_use_the_guide_before_any_account_exists(): void
    {
        config(['services.nvidia.key' => 'test-key']);
        $user = User::factory()->create();

        Http::fake([
            '*/chat/completions' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'occupation' => 'Desarrollador de software',
                            'monthly_income' => 4200000,
                            'extraordinary_income' => 0,
                            'income_cycle' => 'monthly',
                            'payday_first' => null,
                            'payday_second' => null,
                            'questions' => [],
                            'reply' => 'Entendí tu cargo y tu ingreso.',
                        ]),
                    ],
                ]],
            ]),
        ]);

        $this->actingAs($user)
            ->postJson('/api/v1/ai/guide/extract', [
                'section' => 'income',
                'text' => 'Soy desarrollador de software y gano 4.200.000 al mes.',
            ])
            ->assertOk()
            ->assertJsonPath('data.data.occupation', 'Desarrollador de software');
    }
}
