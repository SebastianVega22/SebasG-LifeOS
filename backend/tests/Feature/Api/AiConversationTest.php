<?php

namespace Tests\Feature\Api;

use App\Models\User;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiConversationTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_interview_starts_with_the_first_question_without_calling_the_provider(): void
    {
        Http::fake();
        $user = $this->member();

        $this->actingAs($user)
            ->postJson('/api/v1/ai/onboarding/chat', ['messages' => []])
            ->assertOk()
            ->assertJsonPath('data.status', 'collecting')
            ->assertJsonPath('data.analysis', null)
            ->assertJsonPath('data.missing', ['occupation', 'monthly_income', 'fixed_expenses', 'debts', 'accounts']);

        Http::assertNothingSent();
    }

    public function test_a_ready_answer_missing_required_fields_is_pushed_back_to_collecting(): void
    {
        config(['services.nvidia.key' => 'test-key']);
        Http::fake([
            '*/chat/completions' => $this->fakeAnswer([
                'reply' => 'Listo.',
                'status' => 'ready',
                'profile' => [
                    'occupation' => 'Software engineer',
                    'monthly_income' => 3000000,
                ],
                'recommended_method' => 'snowball',
            ]),
        ]);

        $user = $this->member();

        $this->actingAs($user)
            ->postJson('/api/v1/ai/onboarding/chat', ['messages' => [
                ['role' => 'assistant', 'content' => '¿A qué te dedicas y cuánto ganas?'],
                ['role' => 'user', 'content' => 'Soy ingeniero de software y gano 3 millones al mes.'],
            ]])
            ->assertOk()
            ->assertJsonPath('data.status', 'collecting')
            ->assertJsonPath('data.analysis', null)
            ->assertJsonPath('data.missing', ['fixed_expenses', 'debts', 'accounts'])
            ->assertJsonPath('data.profile.occupation', 'Software engineer')
            ->assertJsonPath('data.profile.monthly_income', '3000000.00')
            ->assertJsonPath('data.reply', 'Detállame tus gastos mensuales: vivienda o arriendo, servicios, alimentación, transporte, salud, ocio y cualquier otro. Para cada uno dime el nombre y el monto mensual.');

        $this->assertDatabaseCount('ai_analyses', 0);
    }

    public function test_a_complete_interview_creates_the_analysis_and_commits_the_profile(): void
    {
        config(['services.nvidia.key' => 'test-key']);
        $user = $this->member();

        Http::fake([
            '*/chat/completions' => $this->fakeAnswer([
                'reply' => 'Ya tengo todo lo necesario. Revisa tu perfil y confirma.',
                'status' => 'ready',
                'summary_message' => 'Ganas 3 millones, tus gastos suman 1 millón y tienes una tarjeta con tasa alta.',
                'recommended_method' => 'avalanche',
                'method_reason' => 'La tarjeta tiene la tasa más alta y conviene atacarla primero.',
                'first_action' => 'Paga mañana un extra de 200.000 a la tarjeta.',
                'profile' => [
                    'occupation' => 'Ingeniero de software',
                    'monthly_income' => 3000000,
                    'extraordinary_income' => 500000,
                    'fixed_expenses' => [
                        ['name' => 'Arriendo', 'monthly_limit' => 800000],
                        ['name' => 'Servicios', 'monthly_limit' => 200000],
                    ],
                    'accounts' => [
                        ['name' => 'Cuenta nomina', 'type' => 'checking', 'balance' => 400000],
                    ],
                    'debts' => [
                        [
                            'name' => 'Tarjeta Nu',
                            'creditor_type' => 'neobank',
                            'current_balance' => 1200000,
                            'interest_rate_ea' => null,
                            'min_payment' => 150000,
                            'emotional_stress_level' => 4,
                            'keep_after_payoff' => false,
                        ],
                    ],
                ],
            ]),
        ]);

        $response = $this->actingAs($user)
            ->postJson('/api/v1/ai/onboarding/chat', ['messages' => [
                ['role' => 'assistant', 'content' => '¿A qué te dedicas?'],
                ['role' => 'user', 'content' => 'Ingeniero, gano 3 millones, arriendo 800 mil, servicios 200 mil, tarjeta Nu con 1.2 millones al 28% y cuota de 150 mil.'],
            ]])
            ->assertOk()
            ->assertJsonPath('data.status', 'ready')
            ->assertJsonPath('data.profile.occupation', 'Ingeniero de software')
            ->assertJsonPath('data.profile.debts.0.interest_rate_ea', '0.00')
            ->assertJsonPath('data.analysis.recommended_method', 'avalanche')
            ->assertJsonPath('data.analysis.is_applied', false);

        $analysisId = $response->json('data.analysis.id');
        $profile = $response->json('data.profile');

        $this->assertDatabaseHas('ai_analyses', [
            'id' => $analysisId,
            'user_id' => $user->id,
            'recommended_method' => 'avalanche',
            'is_applied' => false,
        ]);

        $this->actingAs($user)
            ->postJson('/api/v1/ai/onboarding/commit', [
                'analysis_id' => $analysisId,
                'profile' => $profile,
            ])
            ->assertOk()
            ->assertJsonPath('data.applied.accounts', 1)
            ->assertJsonPath('data.applied.budgets', 2)
            ->assertJsonPath('data.applied.debts', 1);

        $this->assertDatabaseHas('financial_accounts', ['user_id' => $user->id, 'name' => 'Cuenta nomina']);
        $this->assertDatabaseHas('budget_categories', ['user_id' => $user->id, 'name' => 'Arriendo']);
        $this->assertDatabaseHas('debts', [
            'user_id' => $user->id,
            'name' => 'Tarjeta Nu',
            'current_balance' => 1200000,
            'keep_after_payoff' => false,
        ]);

        $settings = $user->refresh()->settingsWithDefaults();
        $this->assertSame('Ingeniero de software', $settings['occupation']);

        $this->actingAs($user)
            ->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('data.needs_onboarding', false);
    }

    public function test_a_debt_without_minimum_payment_requires_confirmation(): void
    {
        config(['services.nvidia.key' => 'test-key']);
        Http::fake([
            '*/chat/completions' => $this->fakeAnswer([
                'reply' => 'Listo.',
                'status' => 'ready',
                'recommended_method' => 'avalanche',
                'profile' => [
                    'occupation' => 'Diseñadora',
                    'monthly_income' => 2000000,
                    'fixed_expenses' => [['name' => 'Arriendo', 'monthly_limit' => 700000]],
                    'accounts' => [['name' => 'Efectivo', 'type' => 'cash', 'balance' => 0]],
                    'debts' => [[
                        'name' => 'Préstamo mamá',
                        'creditor_type' => 'family',
                        'current_balance' => 500000,
                        'interest_rate_ea' => 0,
                        'min_payment' => 0,
                    ]],
                ],
            ]),
        ]);

        $user = $this->member();

        $this->actingAs($user)
            ->postJson('/api/v1/ai/onboarding/chat', ['messages' => [
                ['role' => 'assistant', 'content' => 'Cuéntame de tus deudas.'],
                ['role' => 'user', 'content' => 'Le debo 500 mil a mi mamá.'],
            ]])
            ->assertOk()
            ->assertJsonPath('data.status', 'collecting')
            ->assertJsonPath('data.missing', ['debts']);

        $this->assertDatabaseCount('ai_analyses', 0);
    }

    public function test_the_chat_endpoint_requires_authentication(): void
    {
        $this->postJson('/api/v1/ai/onboarding/chat', ['messages' => []])->assertUnauthorized();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function fakeAnswer(array $payload): PromiseInterface
    {
        return Http::response([
            'choices' => [[
                'message' => ['content' => json_encode($payload)],
            ]],
        ]);
    }

    private function member(): User
    {
        $user = User::factory()->create();
        $user->forceFill(['settings' => ['currency' => 'COP', 'pocket_budget' => 0]])->save();

        return $user;
    }
}
