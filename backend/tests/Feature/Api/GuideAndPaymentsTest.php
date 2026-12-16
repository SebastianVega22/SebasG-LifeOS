<?php

namespace Tests\Feature\Api;

use App\Models\AiAnalysis;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GuideAndPaymentsTest extends TestCase
{
    use RefreshDatabase;

    public function test_guide_extract_returns_only_the_requested_section(): void
    {
        $user = $this->member();
        Http::fake([
            '*/chat/completions' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'occupation' => 'Desarrollador de software',
                            'monthly_income' => 4200000,
                            'extraordinary_income' => 0,
                            'questions' => ['¿Tu salario es neto después de descuentos?'],
                            'reply' => 'Entendí tu cargo y tu ingreso mensual.',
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
            ->assertJsonPath('data.data.occupation', 'Desarrollador de software')
            ->assertJsonPath('data.data.monthly_income', '4200000.00')
            ->assertJsonPath('data.questions.0', '¿Tu salario es neto después de descuentos?')
            ->assertJsonPath('data.reply', 'Entendí tu cargo y tu ingreso mensual.');
    }

    public function test_guide_extract_sends_section_history_and_known_context_to_the_provider(): void
    {
        config(['services.nvidia.key' => 'test-key']);
        $user = $this->member();
        Http::fake([
            '*/chat/completions' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'fixed_expenses' => [['name' => 'Suscripción VPS', 'monthly_limit' => 40000]],
                            'no_fixed_expenses' => false,
                            'questions' => [],
                            'reply' => 'Actualicé la suscripción del VPS.',
                        ]),
                    ],
                ]],
            ]),
        ]);

        $this->actingAs($user)
            ->postJson('/api/v1/ai/guide/extract', [
                'section' => 'expenses',
                'text' => 'Son 40 mil por mes.',
                'context' => [
                    'fixed_expenses' => [['name' => 'Suscripción VPS', 'monthly_limit' => '0']],
                ],
                'history' => [
                    ['role' => 'user', 'content' => '40 mil la suscripción del vps'],
                    ['role' => 'assistant', 'content' => '¿Cuánto pagas exactamente por el VPS?'],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.data.fixed_expenses.0.name', 'Suscripción VPS')
            ->assertJsonPath('data.data.fixed_expenses.0.monthly_limit', '40000.00');

        Http::assertSent(function ($request): bool {
            $messages = $request->data()['messages'] ?? [];

            return count($messages) === 4
                && $messages[0]['role'] === 'system'
                && str_contains($messages[0]['content'], 'Contexto actual de esta sección')
                && str_contains($messages[0]['content'], 'Suscripción VPS')
                && str_contains($messages[0]['content'], 'historial de la conversación')
                && $messages[1]['role'] === 'user'
                && str_contains($messages[1]['content'], 'suscripción del vps')
                && $messages[2]['role'] === 'assistant'
                && str_contains($messages[2]['content'], '¿Cuánto pagas exactamente por el VPS?')
                && $messages[3]['role'] === 'user'
                && $messages[3]['content'] === 'Son 40 mil por mes.';
        });
    }

    public function test_guide_extract_normalizes_debt_and_payment_sections(): void
    {
        $user = $this->member();
        Http::fake([
            '*/chat/completions' => Http::sequence()
                ->push([
                    'choices' => [[
                        'message' => [
                            'content' => json_encode([
                                'debts' => [[
                                    'name' => 'Tarjeta Nu',
                                    'creditor_type' => 'neobank',
                                    'is_credit_card' => true,
                                    'credit_limit' => 6000000,
                                    'current_balance' => 3500000,
                                    'interest_rate_ea' => null,
                                    'min_payment' => 350000,
                                    'emotional_stress_level' => 4,
                                    'keep_after_payoff' => true,
                                    'is_flexible' => false,
                                ]],
                                'no_debts' => false,
                                'questions' => [],
                                'reply' => 'Registré la tarjeta Nu.',
                            ])],
                    ]],
                ])
                ->push([
                    'choices' => [[
                        'message' => [
                            'content' => json_encode([
                                'payments' => [
                                    ['name' => 'Agua', 'amount' => 100000, 'type' => 'expense', 'payment_method' => 'account', 'account_name' => 'Cuenta Nomina', 'card_name' => '', 'debt_name' => '', 'installments' => 1, 'due_day' => 5],
                                    ['name' => 'Suscripción música', 'amount' => 45000, 'type' => 'expense', 'payment_method' => 'credit_card', 'account_name' => '', 'card_name' => 'Tarjeta Nu', 'debt_name' => '', 'installments' => 3, 'due_day' => null],
                                ],
                                'questions' => [],
                                'reply' => 'Registré tus pagos.',
                            ])],
                    ]],
                ]),
        ]);

        $this->actingAs($user)
            ->postJson('/api/v1/ai/guide/extract', [
                'section' => 'debts',
                'text' => 'Tengo una tarjeta Nu con 3.500.000, cupo de 6.000.000 y cuota de 350.000.',
            ])
            ->assertOk()
            ->assertJsonPath('data.data.debts.0.is_credit_card', true)
            ->assertJsonPath('data.data.debts.0.credit_limit', '6000000.00')
            ->assertJsonPath('data.data.debts.0.interest_rate_ea', '0.00')
            ->assertJsonPath('data.data.debts.0.min_payment', '350000.00');

        $this->actingAs($user)
            ->postJson('/api/v1/ai/guide/extract', [
                'section' => 'payments',
                'text' => 'Agua 100 mil de mi cuenta y música 45 mil con la tarjeta a 3 cuotas.',
                'context' => ['accounts' => ['Cuenta Nomina'], 'cards' => ['Tarjeta Nu']],
            ])
            ->assertOk()
            ->assertJsonPath('data.data.payments.0.name', 'Agua')
            ->assertJsonPath('data.data.payments.0.amount', '100000.00')
            ->assertJsonPath('data.data.payments.1.payment_method', 'credit_card')
            ->assertJsonPath('data.data.payments.1.card_name', 'Tarjeta Nu')
            ->assertJsonPath('data.data.payments.1.installments', 3);
    }

    public function test_guide_recommendation_stores_the_analysis_when_the_model_answers(): void
    {
        config(['services.nvidia.key' => 'test-key']);
        $user = $this->member();
        Http::fake([
            '*/chat/completions' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'summary_message' => 'Tus gastos están controlados y la tarjeta tiene la tasa más alta.',
                            'recommended_method' => 'avalanche',
                            'method_reason' => 'La tarjeta Nu tiene 28.5% EA, bastante más que el resto.',
                            'first_action' => 'Abona 200.000 extra a la tarjeta Nu esta semana.',
                        ]),
                    ],
                ]],
            ]),
        ]);

        $this->actingAs($user)
            ->postJson('/api/v1/ai/guide/recommend', ['profile' => $this->fullProfile()])
            ->assertCreated()
            ->assertJsonPath('data.recommended_method', 'avalanche')
            ->assertJsonPath('data.method_reason', 'La tarjeta Nu tiene 28.5% EA, bastante más que el resto.')
            ->assertJsonPath('data.is_applied', false);

        $this->assertDatabaseHas('ai_analyses', [
            'user_id' => $user->id,
            'recommended_method' => 'avalanche',
            'is_applied' => false,
        ]);
    }

    public function test_guide_recommendation_falls_back_when_the_provider_is_unavailable(): void
    {
        config(['services.nvidia.key' => 'test-key']);
        $user = $this->member();
        Http::fake(['*/chat/completions' => Http::response('down', 500)]);

        $profile = $this->fullProfile();
        $profile['debts'][0]['emotional_stress_level'] = 3;
        $profile['debts'][] = [
            'name' => 'Tarjeta Visa',
            'creditor_type' => 'bank',
            'is_credit_card' => true,
            'credit_limit' => 5000000,
            'current_balance' => 2000000,
            'interest_rate_ea' => 30,
            'min_payment' => 300000,
            'emotional_stress_level' => 3,
            'keep_after_payoff' => true,
            'is_flexible' => false,
        ];

        $this->actingAs($user)
            ->postJson('/api/v1/ai/guide/recommend', ['profile' => $profile])
            ->assertCreated()
            ->assertJsonPath('data.recommended_method', 'consolidation');

        $this->assertDatabaseCount('ai_analyses', 1);
    }

    public function test_commit_creates_credit_card_and_recurring_payments_resolved_by_name(): void
    {
        $user = $this->member();
        $analysis = $this->analysisFor($user);

        $this->actingAs($user)
            ->postJson('/api/v1/ai/onboarding/commit', [
                'analysis_id' => $analysis->id,
                'profile' => [
                    'occupation' => 'Ingeniero de software',
                    'monthly_income' => 4200000,
                    'extraordinary_income' => 0,
                    'fixed_expenses' => [['name' => 'Arriendo', 'monthly_limit' => 1100000]],
                    'accounts' => [['name' => 'Cuenta Nomina', 'type' => 'checking', 'balance' => 800000]],
                    'debts' => [[
                        'name' => 'Tarjeta Nu',
                        'creditor_type' => 'neobank',
                        'is_credit_card' => true,
                        'credit_limit' => 5000000,
                        'current_balance' => 1000000,
                        'interest_rate_ea' => 28.5,
                        'min_payment' => 250000,
                        'emotional_stress_level' => 4,
                        'keep_after_payoff' => true,
                        'is_flexible' => false,
                    ]],
                ],
                'recurring_payments' => [
                    [
                        'name' => 'Agua',
                        'type' => 'expense',
                        'amount' => 100000,
                        'payment_method' => 'account',
                        'account_name' => 'Cuenta Nomina',
                        'installments' => 1,
                        'due_day' => 5,
                    ],
                    [
                        'name' => 'Suscripción música',
                        'type' => 'expense',
                        'amount' => 45000,
                        'payment_method' => 'credit_card',
                        'card_name' => 'Tarjeta Nu',
                        'installments' => 3,
                    ],
                    [
                        'name' => 'Cuota Tarjeta Nu',
                        'type' => 'debt_payment',
                        'amount' => 250000,
                        'payment_method' => 'account',
                        'account_name' => 'Cuenta Nomina',
                        'debt_name' => 'Tarjeta Nu',
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.applied.accounts', 1)
            ->assertJsonPath('data.applied.budgets', 1)
            ->assertJsonPath('data.applied.debts', 1)
            ->assertJsonPath('data.applied.recurring_payments', 3);

        $this->assertDatabaseHas('debts', [
            'user_id' => $user->id,
            'name' => 'Tarjeta Nu',
            'is_credit_card' => true,
            'credit_limit' => 5000000,
        ]);

        $this->assertDatabaseHas('recurring_payments', [
            'user_id' => $user->id,
            'name' => 'Suscripción música',
            'payment_method' => 'credit_card',
            'card_debt_id' => $user->debts()->where('name', 'Tarjeta Nu')->value('id'),
            'installments' => 3,
        ]);

        $this->assertDatabaseHas('recurring_payments', [
            'user_id' => $user->id,
            'name' => 'Cuota Tarjeta Nu',
            'type' => 'debt_payment',
            'debt_id' => $user->debts()->where('name', 'Tarjeta Nu')->value('id'),
            'account_id' => $user->financialAccounts()->where('name', 'Cuenta Nomina')->value('id'),
        ]);

        $this->assertSame('Ingeniero de software', $user->refresh()->settingsWithDefaults()['occupation']);
    }

    public function test_card_expense_installments_and_monthly_check_payments_update_balances(): void
    {
        $user = $this->userWithCardAndRecurring();
        $account = $user->financialAccounts()->where('name', 'Cuenta Nomina')->firstOrFail();
        $card = $user->debts()->where('name', 'Tarjeta Nu')->firstOrFail();
        $month = now()->format('Y-m');

        $this->actingAs($user)
            ->getJson('/api/v1/finance/payment-methods')
            ->assertOk()
            ->assertJsonPath('data.accounts.0.name', 'Cuenta Nomina')
            ->assertJsonPath('data.cards.0.name', 'Tarjeta Nu')
            ->assertJsonPath('data.cards.0.available_credit', '4000000.00');

        $expense = $this->actingAs($user)
            ->postJson('/api/v1/finance/transactions', [
                'card_id' => $card->id,
                'category_id' => null,
                'type' => 'expense',
                'amount' => 300000,
                'transaction_date' => now()->toDateString(),
                'description' => 'Televisor',
                'installments' => 3,
            ])
            ->assertCreated()
            ->assertJsonPath('data.debt.current_balance', '1300000.00')
            ->assertJsonPath('data.installment_plan.installments_count', 3)
            ->assertJsonPath('data.installment_plan.installment_amount', '100000.00')
            ->assertJsonPath('data.transaction.installments', 3);

        $planId = $expense->json('data.installment_plan.id');
        $this->assertDatabaseHas('financial_accounts', ['id' => $account->id, 'balance' => 800000]);

        $check = $this->actingAs($user)
            ->getJson('/api/v1/finance/monthly-check?month='.$month)
            ->assertOk()
            ->assertJsonCount(3, 'data.templates')
            ->assertJsonCount(1, 'data.installment_plans')
            ->assertJsonPath('data.installment_plans.0.remaining_installments', 3)
            ->assertJsonPath('data.installment_plans.0.next_amount', '100000.00');

        $templates = collect($check->json('data.templates'))->keyBy('name');

        // Pay the water bill from the bank account.
        $this->actingAs($user)
            ->postJson('/api/v1/finance/monthly-check/'.$templates['Agua']['id'].'/pay', [
                'month' => $month,
            ])
            ->assertCreated()
            ->assertJsonPath('data.transaction.amount', '100000.00')
            ->assertJsonPath('data.account.balance', '700000.00');

        // Paying the same template twice in one month is rejected.
        $this->actingAs($user)
            ->postJson('/api/v1/finance/monthly-check/'.$templates['Agua']['id'].'/pay', [
                'month' => $month,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['template']);

        // Pay the card subscription with 3 installments: card debt increases and a new plan is born.
        $this->actingAs($user)
            ->postJson('/api/v1/finance/monthly-check/'.$templates['Suscripción música']['id'].'/pay', [
                'month' => $month,
                'installments' => 3,
            ])
            ->assertCreated()
            ->assertJsonPath('data.debt.current_balance', '1345000.00')
            ->assertJsonPath('data.installment_plan.installments_count', 3)
            ->assertJsonPath('data.installment_plan.installment_amount', '15000.00');

        // Pay one installment of the TV plan from the account.
        $this->actingAs($user)
            ->postJson('/api/v1/finance/installment-plans/'.$planId.'/pay', [
                'month' => $month,
                'account_id' => $account->id,
            ])
            ->assertCreated()
            ->assertJsonPath('data.transaction.amount', '100000.00')
            ->assertJsonPath('data.installment_plan.remaining_installments', 2)
            ->assertJsonPath('data.installment_plan.remaining_amount', '200000.00')
            ->assertJsonPath('data.account.balance', '600000.00')
            ->assertJsonPath('data.debt.current_balance', '1245000.00');

        $this->actingAs($user)
            ->postJson('/api/v1/finance/installment-plans/'.$planId.'/pay', [
                'month' => $month,
                'account_id' => $account->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['plan']);

        $this->assertDatabaseHas('recurring_payment_logs', [
            'user_id' => $user->id,
            'period' => $month,
            'recurring_payment_id' => $templates['Agua']['id'],
        ]);
    }

    public function test_card_expense_cannot_exceed_available_credit(): void
    {
        $user = $this->userWithCardAndRecurring();
        $card = $user->debts()->where('name', 'Tarjeta Nu')->firstOrFail();

        $this->actingAs($user)
            ->postJson('/api/v1/finance/transactions', [
                'card_id' => $card->id,
                'type' => 'expense',
                'amount' => 4500000,
                'transaction_date' => now()->toDateString(),
                'description' => 'Too expensive',
                'installments' => 1,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['amount']);

        $this->assertSame('1000000.00', $card->refresh()->current_balance);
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

    /**
     * @return array<string, mixed>
     */
    private function fullProfile(): array
    {
        return [
            'occupation' => 'Ingeniero de software',
            'monthly_income' => 4200000,
            'extraordinary_income' => 0,
            'fixed_expenses' => [
                ['name' => 'Arriendo', 'monthly_limit' => 1100000],
                ['name' => 'Servicios', 'monthly_limit' => 320000],
            ],
            'accounts' => [
                ['name' => 'Cuenta Nomina', 'type' => 'checking', 'balance' => 800000],
                ['name' => 'Efectivo', 'type' => 'cash', 'balance' => 200000],
            ],
            'debts' => [[
                'name' => 'Tarjeta Nu',
                'creditor_type' => 'neobank',
                'is_credit_card' => true,
                'credit_limit' => 6000000,
                'current_balance' => 3500000,
                'interest_rate_ea' => 28.5,
                'min_payment' => 350000,
                'emotional_stress_level' => 4,
                'keep_after_payoff' => true,
                'is_flexible' => false,
            ]],
        ];
    }

    private function userWithCardAndRecurring(): User
    {
        $user = $this->member();

        $account = $user->financialAccounts()->create([
            'name' => 'Cuenta Nomina',
            'type' => 'checking',
            'balance' => '800000.00',
        ]);

        $card = $user->debts()->create([
            'name' => 'Tarjeta Nu',
            'creditor_type' => 'neobank',
            'is_credit_card' => true,
            'credit_limit' => '5000000.00',
            'initial_balance' => '1000000.00',
            'current_balance' => '1000000.00',
            'interest_rate_ea' => '28.50',
            'min_payment' => '250000.00',
            'emotional_stress_level' => 4,
            'keep_after_payoff' => true,
            'priority_order' => 1,
            'status' => 'active',
        ]);

        $user->recurringPayments()->create([
            'name' => 'Agua',
            'type' => 'expense',
            'amount' => '100000.00',
            'payment_method' => 'account',
            'account_id' => $account->id,
            'installments' => 1,
            'day_of_month' => 5,
        ]);

        $user->recurringPayments()->create([
            'name' => 'Suscripción música',
            'type' => 'expense',
            'amount' => '45000.00',
            'payment_method' => 'credit_card',
            'card_debt_id' => $card->id,
            'installments' => 3,
        ]);

        $user->recurringPayments()->create([
            'name' => 'Cuota Tarjeta Nu',
            'type' => 'debt_payment',
            'amount' => '250000.00',
            'payment_method' => 'account',
            'account_id' => $account->id,
            'debt_id' => $card->id,
            'installments' => 1,
        ]);

        return $user;
    }
}
