<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiOnboardingTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_advisor_is_reported_as_not_configured_without_a_key(): void
    {
        config(['services.nvidia.key' => null]);

        $this->actingAs(User::factory()->create())
            ->postJson('/api/v1/ai/onboarding/analyze', [
                'story' => 'I earn two million pesos a month and owe money to my family.',
            ])
            ->assertStatus(503)
            ->assertJsonPath('message', 'The AI advisor is not configured. Add NVIDIA_API_KEY to the backend environment.');
    }

    public function test_the_story_is_normalized_and_stored(): void
    {
        config(['services.nvidia.key' => 'test-key']);

        Http::fake([
            '*/chat/completions' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'summary_message' => 'Ganas bien pero tus deudas caras frenan el avance.',
                            'recommended_method' => 'consolidation',
                            'method_reason' => 'Tienes dos deudas por encima del 22% EA.',
                            'first_action' => 'Pide el saldo de las dos tarjetas esta semana.',
                            'profile' => [
                                'monthly_income' => 2000000,
                                'extraordinary_income' => 0,
                                'fixed_expenses' => [
                                    ['name' => 'Rent', 'monthly_limit' => 700000],
                                ],
                                'accounts' => [
                                    ['name' => 'Nomina', 'type' => 'checking', 'balance' => 350000],
                                ],
                                'debts' => [
                                    [
                                        'name' => 'Tarjeta Nu',
                                        'creditor_type' => 'neobank',
                                        'current_balance' => 3000000,
                                        'interest_rate_ea' => 28.5,
                                        'min_payment' => 300000,
                                        'emotional_stress_level' => 9,
                                        'keep_after_payoff' => false,
                                    ],
                                    [
                                        'name' => 'Prestamo mama',
                                        'creditor_type' => 'family',
                                        'current_balance' => 1000000,
                                        'interest_rate_ea' => 0,
                                        'min_payment' => 100000,
                                        'emotional_stress_level' => 5,
                                    ],
                                ],
                            ],
                        ]),
                    ],
                ]],
            ]),
        ]);

        $user = $this->member();

        $response = $this->actingAs($user)
            ->postJson('/api/v1/ai/onboarding/analyze', [
                'story' => 'Gano dos millones al mes, pago 700 mil de arriendo y tengo dos deudas.',
            ])
            ->assertCreated()
            ->assertJsonPath('data.recommended_method', 'consolidation')
            ->assertJsonPath('data.method_label', 'Strategic consolidation')
            ->assertJsonPath('data.profile.monthly_income', '2000000.00')
            ->assertJsonPath('data.profile.fixed_expenses.0.monthly_limit', '700000.00')
            ->assertJsonPath('data.profile.debts.0.emotional_stress_level', 5)
            ->assertJsonPath('data.profile.debts.0.keep_after_payoff', false)
            ->assertJsonPath('data.profile.debts.1.creditor_type', 'family');

        $this->assertSame('900000.00', $response->json('data.metrics.free_cash_flow'));
        $this->assertSame('800000.00', $response->json('data.metrics.attack_power'));

        Http::assertSentCount(1);

        $this->assertDatabaseHas('ai_analyses', [
            'user_id' => $user->id,
            'recommended_method' => 'consolidation',
            'is_applied' => false,
        ]);
    }

    public function test_a_committed_analysis_creates_the_profile_once(): void
    {
        config(['services.nvidia.key' => 'test-key']);

        Http::fake([
            '*/chat/completions' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'summary_message' => 'Ordenemos tus finanzas.',
                            'recommended_method' => 'snowball',
                            'method_reason' => 'Tus deudas son pequeñas y parejas.',
                            'first_action' => 'Registra tus gastos fijos.',
                            'profile' => [
                                'monthly_income' => 1500000,
                                'fixed_expenses' => [
                                    ['name' => 'Rent', 'monthly_limit' => 600000],
                                ],
                                'accounts' => [
                                    ['name' => 'Nomina', 'type' => 'checking', 'balance' => 200000],
                                ],
                                'debts' => [
                                    [
                                        'name' => 'Tarjeta',
                                        'creditor_type' => 'bank',
                                        'current_balance' => 500000,
                                        'interest_rate_ea' => 24,
                                        'min_payment' => 50000,
                                        'emotional_stress_level' => 3,
                                        'keep_after_payoff' => false,
                                        'is_flexible' => true,
                                    ],
                                ],
                            ],
                        ]),
                    ],
                ]],
            ]),
        ]);

        $user = $this->member();

        $analysis = $this->actingAs($user)
            ->postJson('/api/v1/ai/onboarding/analyze', [
                'story' => 'Gano un millon y medio y tengo una tarjeta de 500 mil.',
            ])
            ->assertCreated()
            ->json('data');

        $this->actingAs($user)
            ->postJson('/api/v1/ai/onboarding/commit', [
                'analysis_id' => $analysis['id'],
                'profile' => [
                    'monthly_income' => $analysis['profile']['monthly_income'],
                    'accounts' => $analysis['profile']['accounts'],
                    'fixed_expenses' => $analysis['profile']['fixed_expenses'],
                    'debts' => $analysis['profile']['debts'],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.applied.accounts', 1)
            ->assertJsonPath('data.applied.budgets', 1)
            ->assertJsonPath('data.applied.debts', 1)
            ->assertJsonPath('data.analysis.is_applied', true);

        $this->assertDatabaseHas('financial_accounts', ['user_id' => $user->id, 'name' => 'Nomina']);
        $this->assertDatabaseHas('budget_categories', ['user_id' => $user->id, 'name' => 'Rent']);
        $this->assertDatabaseHas('debts', [
            'user_id' => $user->id,
            'name' => 'Tarjeta',
            'current_balance' => 500000,
            'emotional_stress_level' => 3,
        ]);

        $this->actingAs($user)
            ->postJson('/api/v1/ai/onboarding/commit', [
                'analysis_id' => $analysis['id'],
                'profile' => ['debts' => $analysis['profile']['debts']],
            ])
            ->assertStatus(409)
            ->assertJsonPath(
                'message',
                'The initial Guide is locked because your financial profile is already loaded.',
            );

        $this->assertDatabaseCount('debts', 1);
    }

    public function test_history_lists_recent_analyses(): void
    {
        $user = $this->member();

        $user->aiAnalyses()->create([
            'raw_story' => 'Historia',
            'summary_message' => 'Resumen',
            'recommended_method' => 'avalanche',
            'method_reason' => 'Razón',
            'first_action' => 'Acción',
            'extracted_payload' => ['profile' => [], 'metrics' => []],
        ]);

        $this->actingAs($user)->getJson('/api/v1/ai/history')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.recommended_method', 'avalanche')
            ->assertJsonPath('data.0.method_label', 'Avalanche');
    }

    public function test_the_ai_endpoints_require_authentication(): void
    {
        $this->postJson('/api/v1/ai/onboarding/analyze', ['story' => 'x'])->assertUnauthorized();
        $this->getJson('/api/v1/ai/history')->assertUnauthorized();
        $this->postJson('/api/v1/ai/onboarding/commit', ['analysis_id' => 1])->assertUnauthorized();
    }

    private function member(): User
    {
        $user = User::factory()->create();
        $user->forceFill(['settings' => ['currency' => 'COP', 'pocket_budget' => 100000]])->save();

        return $user;
    }
}
