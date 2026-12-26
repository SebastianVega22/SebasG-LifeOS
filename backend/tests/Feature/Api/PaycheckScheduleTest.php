<?php

namespace Tests\Feature\Api;

use App\Models\AiAnalysis;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PaycheckScheduleTest extends TestCase
{
    use RefreshDatabase;

    public function test_settings_validate_paydays_and_clear_paychecks_when_switching_to_monthly(): void
    {
        $user = $this->member();
        $account = $user->financialAccounts()->create([
            'name' => 'Cuenta Nomina',
            'type' => 'checking',
            'balance' => '1000000.00',
            'is_active' => true,
        ]);
        $payment = $user->recurringPayments()->create([
            'name' => 'Agua',
            'type' => 'expense',
            'amount' => '100000.00',
            'payment_method' => 'account',
            'account_id' => $account->id,
            'paycheck' => 1,
            'installments' => 1,
        ]);

        $this->actingAs($user)
            ->patchJson('/api/v1/settings', [
                'income_cycle' => 'biweekly',
                'paydays' => [20, 5],
            ])
            ->assertOk()
            ->assertJsonPath('data.income_cycle', 'biweekly')
            ->assertJsonPath('data.paydays.0', 20)
            ->assertJsonPath('data.paydays.1', 5);

        $this->actingAs($user)
            ->patchJson('/api/v1/settings', ['paydays' => [0, 32]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['paydays.0', 'paydays.1']);

        $this->actingAs($user)
            ->patchJson('/api/v1/settings', ['income_cycle' => 'monthly'])
            ->assertOk()
            ->assertJsonPath('data.income_cycle', 'monthly')
            ->assertJsonPath('data.paydays', []);

        $this->assertNull($payment->fresh()->paycheck);
    }

    public function test_settings_default_biweekly_paydays_when_omitted(): void
    {
        $user = $this->member();

        $this->actingAs($user)
            ->patchJson('/api/v1/settings', ['income_cycle' => 'biweekly'])
            ->assertOk()
            ->assertJsonPath('data.paydays.0', 15)
            ->assertJsonPath('data.paydays.1', 30);
    }

    public function test_guide_income_extracts_biweekly_frequency_and_paydays_from_text_and_context(): void
    {
        config(['services.nvidia.key' => 'test-key']);
        $user = $this->member();

        Http::fake([
            '*/chat/completions' => Http::sequence()
                ->push($this->fakePayload([
                    'occupation' => 'Desarrollador de software',
                    'monthly_income' => 4200000,
                    'extraordinary_income' => 0,
                    'income_cycle' => 'monthly',
                    'payday_first' => null,
                    'payday_second' => null,
                    'questions' => [],
                    'reply' => 'Entendí que te pagan quincenal.',
                ]))
                ->push($this->fakePayload([
                    'occupation' => '',
                    'monthly_income' => 4200000,
                    'extraordinary_income' => 0,
                    'income_cycle' => 'monthly',
                    'payday_first' => null,
                    'payday_second' => null,
                    'questions' => [],
                    'reply' => 'Mantuve tu frecuencia quincenal.',
                ])),
        ]);

        $this->actingAs($user)
            ->postJson('/api/v1/ai/guide/extract', [
                'section' => 'income',
                'text' => 'Soy desarrollador y me pagan quincenal los días 20 y 5, gano 4.200.000.',
                'context' => [
                    'occupation' => '',
                    'monthly_income' => '',
                    'extraordinary_income' => '',
                    'income_cycle' => 'monthly',
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.data.income_cycle', 'biweekly')
            ->assertJsonPath('data.data.payday_first', 20)
            ->assertJsonPath('data.data.payday_second', 5);

        $this->actingAs($user)
            ->postJson('/api/v1/ai/guide/extract', [
                'section' => 'income',
                'text' => 'Gano 4.200.000 al mes.',
                'context' => [
                    'occupation' => 'Desarrollador de software',
                    'monthly_income' => '4200000.00',
                    'extraordinary_income' => '0.00',
                    'income_cycle' => 'biweekly',
                    'payday_first' => 20,
                    'payday_second' => 5,
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.data.income_cycle', 'biweekly')
            ->assertJsonPath('data.data.payday_first', 20)
            ->assertJsonPath('data.data.payday_second', 5);

        Http::assertSent(function ($request): bool {
            $system = $request->data()['messages'][0]['content'] ?? '';

            return str_contains($system, 'income_cycle debe ser "biweekly"')
                && str_contains($system, 'paycheck = 1');
        });
    }

    public function test_guide_payments_assign_paychecks_only_when_biweekly_and_ask_for_missing_ones(): void
    {
        config(['services.nvidia.key' => 'test-key']);
        $user = $this->member();

        $paymentsPayload = [
            'payments' => [
                ['name' => 'Agua', 'amount' => 100000, 'type' => 'expense', 'payment_method' => 'account', 'account_name' => 'Cuenta Nomina', 'paycheck' => 1],
                ['name' => 'Luz', 'amount' => 80000, 'type' => 'expense', 'payment_method' => 'account', 'account_name' => 'Cuenta Nomina', 'paycheck' => null],
            ],
            'questions' => [],
            'reply' => 'Registré tus pagos.',
        ];
        $monthlyPayload = [
            'payments' => [
                ['name' => 'Agua', 'amount' => 100000, 'type' => 'expense', 'payment_method' => 'account', 'account_name' => 'Cuenta Nomina', 'paycheck' => 1],
                ['name' => 'Luz', 'amount' => 80000, 'type' => 'expense', 'payment_method' => 'account', 'account_name' => 'Cuenta Nomina', 'paycheck' => 2],
            ],
            'questions' => [],
            'reply' => 'Registré tus pagos mensuales.',
        ];

        Http::fake([
            '*/chat/completions' => Http::sequence()
                ->push($this->fakePayload($paymentsPayload))
                ->push($this->fakePayload($monthlyPayload)),
        ]);

        $biweekly = $this->actingAs($user)
            ->postJson('/api/v1/ai/guide/extract', [
                'section' => 'payments',
                'text' => 'Agua 100 mil con la primera quincena y luz 80 mil.',
                'context' => [
                    'accounts' => ['Cuenta Nomina'],
                    'income_cycle' => 'biweekly',
                    'payday_first' => 15,
                    'payday_second' => 30,
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.data.payments.0.paycheck', 1)
            ->assertJsonPath('data.data.payments.1.paycheck', null);

        $questions = $biweekly->json('data.questions');
        $this->assertContains('¿Con cuál quincena se paga: Luz?', $questions);

        $this->actingAs($user)
            ->postJson('/api/v1/ai/guide/extract', [
                'section' => 'payments',
                'text' => 'Agua 100 mil y luz 80 mil.',
                'context' => [
                    'accounts' => ['Cuenta Nomina'],
                    'income_cycle' => 'monthly',
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.data.payments.0.paycheck', null)
            ->assertJsonPath('data.data.payments.1.paycheck', null)
            ->assertJsonPath('data.questions', []);

        Http::assertSent(function ($request): bool {
            $system = $request->data()['messages'][0]['content'] ?? '';

            return str_contains($system, '"paycheck":null')
                && str_contains($system, 'Si income_cycle es "monthly", paycheck debe ser null');
        });
    }

    public function test_guide_commit_persists_biweekly_frequency_paydays_and_paychecks(): void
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
                    'income_cycle' => 'biweekly',
                    'payday_first' => 20,
                    'payday_second' => 5,
                    'fixed_expenses' => [],
                    'accounts' => [['name' => 'Cuenta Nomina', 'type' => 'checking', 'balance' => 800000]],
                    'debts' => [],
                ],
                'recurring_payments' => [
                    [
                        'name' => 'Arriendo',
                        'type' => 'expense',
                        'amount' => 1100000,
                        'payment_method' => 'account',
                        'account_name' => 'Cuenta Nomina',
                        'paycheck' => 1,
                    ],
                    [
                        'name' => 'Luz',
                        'type' => 'expense',
                        'amount' => 80000,
                        'payment_method' => 'account',
                        'account_name' => 'Cuenta Nomina',
                        'paycheck' => 2,
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.applied.recurring_payments', 2);

        $settings = $user->refresh()->settingsWithDefaults();
        $this->assertSame('biweekly', $settings['income_cycle']);
        $this->assertSame([20, 5], $settings['paydays']);
        $this->assertDatabaseHas('recurring_payments', [
            'user_id' => $user->id,
            'name' => 'Arriendo',
            'paycheck' => 1,
        ]);
        $this->assertDatabaseHas('recurring_payments', [
            'user_id' => $user->id,
            'name' => 'Luz',
            'paycheck' => 2,
        ]);

        $secondUser = $this->member();
        $secondAnalysis = $this->analysisFor($secondUser);
        $this->actingAs($secondUser)
            ->postJson('/api/v1/ai/onboarding/commit', [
                'analysis_id' => $secondAnalysis->id,
                'profile' => [
                    'income_cycle' => 'biweekly',
                    'payday_first' => 20,
                    'payday_second' => 5,
                    'accounts' => [['name' => 'Cuenta Nomina', 'type' => 'checking', 'balance' => 800000]],
                    'fixed_expenses' => [],
                    'debts' => [],
                ],
                'recurring_payments' => [
                    [
                        'name' => 'Internet',
                        'type' => 'expense',
                        'amount' => 100000,
                        'payment_method' => 'account',
                        'account_name' => 'Cuenta Nomina',
                    ],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['recurring_payments']);

        $this->assertDatabaseMissing('recurring_payments', [
            'user_id' => $secondUser->id,
            'name' => 'Internet',
        ]);
    }

    public function test_monthly_check_and_recurring_endpoints_enforce_paycheck_rules(): void
    {
        $user = $this->member();
        $user->forceFill(['settings' => [
            'currency' => 'COP',
            'pocket_budget' => 0,
            'income_cycle' => 'biweekly',
            'paydays' => [15, 30],
        ]])->save();

        $account = $user->financialAccounts()->create([
            'name' => 'Cuenta Nomina',
            'type' => 'checking',
            'balance' => '1000000.00',
            'is_active' => true,
        ]);
        $month = now()->format('Y-m');

        $this->actingAs($user)
            ->postJson('/api/v1/finance/recurring-payments', [
                'name' => 'Agua',
                'type' => 'expense',
                'amount' => 100000,
                'payment_method' => 'account',
                'account_id' => $account->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['paycheck']);

        $created = $this->actingAs($user)
            ->postJson('/api/v1/finance/recurring-payments', [
                'name' => 'Agua',
                'type' => 'expense',
                'amount' => 100000,
                'payment_method' => 'account',
                'account_id' => $account->id,
                'paycheck' => 1,
            ])
            ->assertCreated()
            ->assertJsonPath('data.paycheck', 1);

        $templateId = $created->json('data.id');

        $this->actingAs($user)
            ->postJson('/api/v1/finance/recurring-payments', [
                'name' => 'Luz',
                'type' => 'expense',
                'amount' => 80000,
                'payment_method' => 'account',
                'account_id' => $account->id,
                'paycheck' => 2,
            ])
            ->assertCreated()
            ->assertJsonPath('data.paycheck', 2);

        $this->actingAs($user)
            ->getJson('/api/v1/finance/monthly-check?month='.$month)
            ->assertOk()
            ->assertJsonPath('data.income_cycle', 'biweekly')
            ->assertJsonPath('data.paydays.0', 15)
            ->assertJsonPath('data.paydays.1', 30)
            ->assertJsonPath('data.templates.0.paycheck', 1)
            ->assertJsonPath('data.templates.1.paycheck', 2);

        $this->actingAs($user)
            ->patchJson('/api/v1/finance/recurring-payments/'.$templateId, ['paycheck' => null])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['paycheck']);

        $this->actingAs($user)
            ->patchJson('/api/v1/finance/recurring-payments/'.$templateId, ['paycheck' => 2])
            ->assertOk()
            ->assertJsonPath('data.paycheck', 2);

        $this->actingAs($user)
            ->patchJson('/api/v1/settings', ['income_cycle' => 'monthly'])
            ->assertOk();

        $this->actingAs($user)
            ->getJson('/api/v1/finance/monthly-check?month='.$month)
            ->assertOk()
            ->assertJsonPath('data.income_cycle', 'monthly')
            ->assertJsonPath('data.paydays', [])
            ->assertJsonPath('data.templates.0.paycheck', null)
            ->assertJsonPath('data.templates.1.paycheck', null);

        $this->actingAs($user)
            ->postJson('/api/v1/finance/recurring-payments', [
                'name' => 'Internet',
                'type' => 'expense',
                'amount' => 100000,
                'payment_method' => 'account',
                'account_id' => $account->id,
                'paycheck' => 1,
            ])
            ->assertCreated()
            ->assertJsonPath('data.paycheck', null);
    }

    public function test_recommendations_warn_when_a_paycheck_is_overloaded(): void
    {
        $user = $this->member();
        $user->forceFill(['settings' => [
            'currency' => 'COP',
            'pocket_budget' => 0,
            'income_cycle' => 'biweekly',
            'paydays' => [15, 30],
        ]])->save();

        $account = $user->financialAccounts()->create([
            'name' => 'Cuenta Nomina',
            'type' => 'checking',
            'balance' => '100000.00',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->postJson('/api/v1/finance/transactions', [
                'type' => 'income',
                'amount' => 1000000,
                'transaction_date' => now()->toDateString(),
                'description' => 'Salario',
                'account_id' => $account->id,
            ])
            ->assertCreated();

        $user->recurringPayments()->create([
            'name' => 'Arriendo',
            'type' => 'expense',
            'amount' => '600000.00',
            'payment_method' => 'account',
            'account_id' => $account->id,
            'paycheck' => 1,
            'installments' => 1,
        ]);

        $response = $this->actingAs($user)
            ->getJson('/api/v1/finance/recommendations')
            ->assertOk();

        $pressure = collect($response->json('data.recommendations'))
            ->firstWhere('code', 'paycheck_pressure');

        $this->assertIsArray($pressure);
        $this->assertSame(1, $pressure['data']['paycheck']);
        $this->assertSame(15, $pressure['data']['payday']);
        $this->assertSame('600000.00', $pressure['data']['total']);
        $this->assertSame('500000.00', $pressure['data']['income_per_paycheck']);
        $this->assertSame('100000.00', $pressure['data']['overage']);
    }

    public function test_assistant_requires_and_updates_paychecks_when_biweekly(): void
    {
        config(['services.nvidia.key' => 'test-key']);
        $user = $this->member();
        $user->forceFill(['settings' => [
            'currency' => 'COP',
            'pocket_budget' => 0,
            'income_cycle' => 'biweekly',
            'paydays' => [15, 30],
        ]])->save();

        $account = $user->financialAccounts()->create([
            'name' => 'Cuenta Nomina',
            'type' => 'checking',
            'balance' => '1000000.00',
            'is_active' => true,
        ]);

        Http::fake([
            '*/chat/completions' => Http::response($this->fakePayload([
                'reply' => 'Listo.',
                'actions' => [
                    ['type' => 'create_recurring_payment', 'data' => [
                        'name' => 'Luz',
                        'type' => 'expense',
                        'amount' => 80000,
                        'payment_method' => 'account',
                        'account' => 'Cuenta Nomina',
                        'paycheck' => 2,
                    ]],
                    ['type' => 'create_recurring_payment', 'data' => [
                        'name' => 'Agua',
                        'type' => 'expense',
                        'amount' => 100000,
                        'payment_method' => 'account',
                        'account' => 'Cuenta Nomina',
                    ]],
                    ['type' => 'update_recurring_payment', 'target' => 'Luz', 'data' => [
                        'paycheck' => 1,
                    ]],
                ],
            ])),
        ]);

        $this->actingAs($user)
            ->postJson('/api/v1/ai/assistant', [
                'message' => 'Luz con la segunda quincena, agua sin quincena y luego pasa luz a la primera.',
                'language' => 'es',
            ])
            ->assertOk()
            ->assertJsonPath('data.applied', 2)
            ->assertJsonPath('data.errors', 1)
            ->assertJsonPath('data.actions.0.ok', true)
            ->assertJsonPath('data.actions.1.ok', false)
            ->assertJsonPath('data.actions.2.ok', true);

        $this->assertDatabaseMissing('recurring_payments', [
            'user_id' => $user->id,
            'name' => 'Agua',
        ]);
        $this->assertDatabaseHas('recurring_payments', [
            'user_id' => $user->id,
            'name' => 'Luz',
            'account_id' => $account->id,
            'paycheck' => 1,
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
