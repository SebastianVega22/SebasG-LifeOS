<?php

namespace Tests\Feature\Api;

use App\Models\AiAnalysis;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GuidePaymentLinkingTest extends TestCase
{
    use RefreshDatabase;

    public function test_payment_named_nu_links_to_debt_and_uses_its_minimum_payment(): void
    {
        config(['services.nvidia.key' => 'test-key']);
        $user = $this->member();

        Http::fake([
            '*/chat/completions' => Http::response($this->fakePayload([
                'payments' => [[
                    'name' => 'Nu',
                    'amount' => 50000,
                    'type' => 'expense',
                    'payment_method' => 'credit_card',
                    'category_name' => '',
                    'account_name' => '',
                    'card_name' => '',
                    'debt_name' => '',
                    'installments' => 1,
                    'due_day' => null,
                ]],
                'questions' => [],
                'reply' => 'Registré el pago de Nu.',
            ])),
        ]);

        $response = $this->actingAs($user)
            ->postJson('/api/v1/ai/guide/extract', [
                'section' => 'payments',
                'text' => 'Pago Nu',
                'context' => [
                    'accounts' => [['name' => 'Cuenta Nomina', 'type' => 'checking', 'balance' => '800000.00']],
                    'cards' => [['name' => 'Tarjeta Nu', 'min_payment' => '350000.00']],
                    'debts' => [[
                        'name' => 'Tarjeta Nu',
                        'is_credit_card' => true,
                        'current_balance' => '3500000.00',
                        'credit_limit' => '6000000.00',
                        'min_payment' => '350000.00',
                        'no_min_payment' => false,
                    ]],
                    'fixed_expenses' => [],
                    'income_cycle' => 'monthly',
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.data.payments.0.name', 'Nu')
            ->assertJsonPath('data.data.payments.0.type', 'debt_payment')
            ->assertJsonPath('data.data.payments.0.payment_method', 'account')
            ->assertJsonPath('data.data.payments.0.debt_name', 'Tarjeta Nu')
            ->assertJsonPath('data.data.payments.0.card_name', '')
            ->assertJsonPath('data.data.payments.0.amount', '350000.00')
            ->assertJsonPath('data.data.payments.0.account_name', 'Cuenta Nomina');

        $this->assertNotContains('¿Cuánto pagas por Nu?', $response->json('data.questions'));

        Http::assertSent(function ($request): bool {
            $system = $request->data()['messages'][0]['content'] ?? '';

            return str_contains($system, 'fixed_expenses con su monthly_limit')
                && str_contains($system, 'nunca inventes montos como 50000')
                && str_contains($system, '"category_name":""');
        });
    }

    public function test_payment_named_like_a_fixed_expense_uses_registered_amount_and_category(): void
    {
        config(['services.nvidia.key' => 'test-key']);
        $user = $this->member();

        Http::fake([
            '*/chat/completions' => Http::response($this->fakePayload([
                'payments' => [
                    [
                        'name' => 'arriendo',
                        'amount' => 50000,
                        'type' => 'expense',
                        'payment_method' => 'account',
                        'category_name' => '',
                        'account_name' => '',
                        'card_name' => '',
                        'debt_name' => '',
                        'installments' => 1,
                        'due_day' => null,
                    ],
                    [
                        'name' => 'Internet',
                        'amount' => 0,
                        'type' => 'expense',
                        'payment_method' => 'credit_card',
                        'category_name' => '',
                        'account_name' => '',
                        'card_name' => 'Nu',
                        'debt_name' => '',
                        'installments' => 1,
                        'due_day' => null,
                    ],
                ],
                'questions' => [],
                'reply' => 'Registré tus pagos.',
            ])),
        ]);

        $this->actingAs($user)
            ->postJson('/api/v1/ai/guide/extract', [
                'section' => 'payments',
                'text' => 'Pago arriendo e internet con la tarjeta Nu.',
                'context' => [
                    'accounts' => [['name' => 'Cuenta Nomina', 'type' => 'checking', 'balance' => '800000.00']],
                    'cards' => [['name' => 'Tarjeta Nu']],
                    'debts' => [[
                        'name' => 'Tarjeta Nu',
                        'is_credit_card' => true,
                        'min_payment' => '350000.00',
                        'no_min_payment' => false,
                    ]],
                    'fixed_expenses' => [
                        ['name' => 'Arriendo', 'monthly_limit' => '1100000.00'],
                        ['name' => 'Internet', 'monthly_limit' => '90000.00'],
                    ],
                    'income_cycle' => 'monthly',
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.data.payments.0.name', 'arriendo')
            ->assertJsonPath('data.data.payments.0.amount', '1100000.00')
            ->assertJsonPath('data.data.payments.0.category_name', 'Arriendo')
            ->assertJsonPath('data.data.payments.0.account_name', 'Cuenta Nomina')
            ->assertJsonPath('data.data.payments.1.type', 'expense')
            ->assertJsonPath('data.data.payments.1.payment_method', 'credit_card')
            ->assertJsonPath('data.data.payments.1.card_name', 'Tarjeta Nu')
            ->assertJsonPath('data.data.payments.1.category_name', 'Internet')
            ->assertJsonPath('data.data.payments.1.amount', '90000.00');
    }

    public function test_card_subscription_matches_card_and_never_invents_a_missing_amount(): void
    {
        config(['services.nvidia.key' => 'test-key']);
        $user = $this->member();

        Http::fake([
            '*/chat/completions' => Http::response($this->fakePayload([
                'payments' => [
                    [
                        'name' => 'Suscripción Netflix',
                        'amount' => 0,
                        'type' => 'debt_payment',
                        'payment_method' => 'credit_card',
                        'category_name' => '',
                        'account_name' => '',
                        'card_name' => 'Nu',
                        'debt_name' => '',
                        'installments' => 1,
                        'due_day' => null,
                    ],
                    [
                        'name' => 'Suscripción música',
                        'amount' => 45000,
                        'type' => 'expense',
                        'payment_method' => 'credit_card',
                        'category_name' => '',
                        'account_name' => '',
                        'card_name' => 'Nu',
                        'debt_name' => '',
                        'installments' => 3,
                        'due_day' => null,
                    ],
                ],
                'questions' => [],
                'reply' => 'Registré tus suscripciones.',
            ])),
        ]);

        $response = $this->actingAs($user)
            ->postJson('/api/v1/ai/guide/extract', [
                'section' => 'payments',
                'text' => 'Netflix con la tarjeta Nu y música 45 mil con Nu a 3 cuotas.',
                'context' => [
                    'accounts' => [['name' => 'Cuenta Nomina', 'type' => 'checking', 'balance' => '800000.00']],
                    'cards' => [['name' => 'Tarjeta Nu', 'min_payment' => '350000.00']],
                    'debts' => [[
                        'name' => 'Tarjeta Nu',
                        'is_credit_card' => true,
                        'min_payment' => '350000.00',
                        'no_min_payment' => false,
                    ]],
                    'fixed_expenses' => [],
                    'income_cycle' => 'monthly',
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.data.payments.0.type', 'expense')
            ->assertJsonPath('data.data.payments.0.payment_method', 'credit_card')
            ->assertJsonPath('data.data.payments.0.card_name', 'Tarjeta Nu')
            ->assertJsonPath('data.data.payments.0.amount', '0.00')
            ->assertJsonPath('data.data.payments.1.type', 'expense')
            ->assertJsonPath('data.data.payments.1.payment_method', 'credit_card')
            ->assertJsonPath('data.data.payments.1.card_name', 'Tarjeta Nu')
            ->assertJsonPath('data.data.payments.1.amount', '45000.00');

        $this->assertContains('¿Cuánto pagas por Suscripción Netflix?', $response->json('data.questions'));
    }

    public function test_commit_links_recurring_payment_to_budget_category_by_category_name(): void
    {
        $user = $this->member();
        $analysis = $this->analysisFor($user);

        $this->actingAs($user)
            ->postJson('/api/v1/ai/onboarding/commit', [
                'analysis_id' => $analysis->id,
                'profile' => [
                    'occupation' => 'Analista',
                    'monthly_income' => 4000000,
                    'extraordinary_income' => 0,
                    'income_cycle' => 'monthly',
                    'fixed_expenses' => [
                        ['name' => 'Arriendo', 'monthly_limit' => 1100000],
                    ],
                    'accounts' => [['name' => 'Cuenta Nomina', 'type' => 'checking', 'balance' => 800000]],
                    'debts' => [],
                ],
                'recurring_payments' => [[
                    'name' => 'Arriendo',
                    'type' => 'expense',
                    'amount' => 1100000,
                    'payment_method' => 'account',
                    'category_name' => 'Arriendo',
                    'account_name' => 'Cuenta Nomina',
                ]],
            ])
            ->assertOk()
            ->assertJsonPath('data.applied.budgets', 1)
            ->assertJsonPath('data.applied.recurring_payments', 1);

        $categoryId = $user->budgetCategories()->where('name', 'Arriendo')->value('id');

        $this->assertNotNull($categoryId);
        $this->assertDatabaseHas('recurring_payments', [
            'user_id' => $user->id,
            'name' => 'Arriendo',
            'category_id' => $categoryId,
            'amount' => 1100000,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function fakePayload(array $payload): array
    {
        return [
            'choices' => [[
                'message' => ['content' => json_encode($payload)],
            ]],
        ];
    }

    private function member(): User
    {
        $user = User::factory()->create();
        $user->forceFill(['settings' => ['currency' => 'COP', 'pocket_budget' => 0]])->save();

        return $user;
    }

    private function analysisFor(User $user): AiAnalysis
    {
        return $user->aiAnalyses()->create([
            'raw_story' => 'Guide test',
            'summary_message' => 'Resumen',
            'recommended_method' => 'avalanche',
            'method_reason' => 'Razón',
            'first_action' => 'Acción',
            'extracted_payload' => ['profile' => [], 'metrics' => []],
            'is_applied' => false,
        ]);
    }
}
