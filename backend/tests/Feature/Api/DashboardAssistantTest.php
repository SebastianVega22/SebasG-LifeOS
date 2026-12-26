<?php

namespace Tests\Feature\Api;

use App\Models\User;
use App\Support\TextVectorizer;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DashboardAssistantTest extends TestCase
{
    use RefreshDatabase;

    public function test_assistant_applies_actions_and_stores_vectorized_messages(): void
    {
        config(['services.nvidia.key' => 'test-key']);
        $user = $this->member();

        $account = $user->financialAccounts()->create([
            'name' => 'Cuenta Nomina',
            'type' => 'checking',
            'balance' => '1000000.00',
            'is_active' => true,
        ]);
        $user->budgetCategories()->create([
            'name' => 'Ocio',
            'type' => 'leisure_rewards',
            'monthly_limit' => '200000.00',
            'alert_pct' => 80,
        ]);
        $user->debts()->create([
            'name' => 'Tarjeta Nu',
            'creditor_type' => 'neobank',
            'is_credit_card' => true,
            'credit_limit' => '5000000.00',
            'initial_balance' => '100000.00',
            'current_balance' => '100000.00',
            'interest_rate_ea' => '28.50',
            'min_payment' => '50000.00',
            'emotional_stress_level' => 4,
            'keep_after_payoff' => true,
            'priority_order' => 1,
            'status' => 'active',
        ]);

        Http::fake([
            '*/chat/completions' => $this->fakeAnswer([
                'reply' => 'Listo: actualicé tu cuenta, registré el gasto, ajusté la tarjeta y tu configuración.',
                'actions' => [
                    ['type' => 'update_account', 'target' => 'Cuenta Nomina', 'data' => ['balance' => 1200000]],
                    ['type' => 'record_transaction', 'data' => [
                        'type' => 'expense',
                        'amount' => 50000,
                        'description' => 'Mercado',
                        'transaction_date' => '2026-12-20',
                        'account' => 'Cuenta Nomina',
                    ]],
                    ['type' => 'update_debt', 'target' => 'Tarjeta Nu', 'data' => [
                        'interest_rate_ea' => 30.5,
                        'min_payment' => 90000,
                    ]],
                    ['type' => 'update_settings', 'data' => [
                        'pocket_budget' => 300000,
                        'debt_strategy' => 'avalanche',
                    ]],
                    ['type' => 'create_recurring_payment', 'data' => [
                        'name' => 'Agua',
                        'type' => 'expense',
                        'amount' => 100000,
                        'payment_method' => 'account',
                        'account' => 'Cuenta Nomina',
                        'day_of_month' => 10,
                    ]],
                ],
            ]),
        ]);

        $response = $this->actingAs($user)
            ->postJson('/api/v1/ai/assistant', [
                'message' => 'Actualiza mi cuenta a 1.200.000, gasta 50 mil en mercado, sube la tarjeta Nu al 30.5%, cambia mi bolsillo a 300 mil y agrega agua por 100 mil el día 10.',
                'language' => 'es',
            ])
            ->assertOk()
            ->assertJsonPath('data.applied', 5)
            ->assertJsonPath('data.errors', 0)
            ->assertJsonPath('data.actions.0.ok', true)
            ->assertJsonPath('data.actions.1.ok', true)
            ->assertJsonPath('data.actions.2.ok', true)
            ->assertJsonPath('data.actions.3.ok', true)
            ->assertJsonPath('data.actions.4.ok', true);

        $this->assertNotEmpty($response->json('data.reply'));

        $this->assertSame('1150000.00', $account->fresh()->balance);
        $this->assertDatabaseHas('transactions', [
            'user_id' => $user->id,
            'type' => 'expense',
            'amount' => 50000,
            'description' => 'Mercado',
        ]);
        $this->assertDatabaseHas('debts', [
            'user_id' => $user->id,
            'name' => 'Tarjeta Nu',
            'interest_rate_ea' => 30.5,
            'min_payment' => 90000,
        ]);
        $this->assertDatabaseHas('budget_categories', [
            'user_id' => $user->id,
            'name' => 'Ocio',
            'monthly_limit' => 200000,
        ]);
        $this->assertDatabaseHas('recurring_payments', [
            'user_id' => $user->id,
            'name' => 'Agua',
            'amount' => 100000,
            'account_id' => $account->id,
            'day_of_month' => 10,
        ]);

        $settings = $user->fresh()->settingsWithDefaults();
        $this->assertSame(300000, $settings['pocket_budget']);
        $this->assertSame('avalanche', $settings['debt_strategy']);

        $this->assertDatabaseCount('ai_assistant_messages', 2);
        $messages = $user->aiAssistantMessages()->orderBy('id')->get();
        $this->assertSame('user', $messages[0]->role);
        $this->assertSame('assistant', $messages[1]->role);
        $this->assertIsArray($messages[0]->embedding);
        $this->assertNotEmpty($messages[0]->embedding);
        $this->assertIsArray($messages[1]->embedding);
        $this->assertCount(5, $messages[1]->actions);

        Http::assertSent(function ($request) use ($user): bool {
            $system = $request->data()['messages'][0]['content'] ?? '';

            return $request->url() === $this->completionsUrl()
                && str_contains($system, 'ESTADO ACTUAL DEL USUARIO')
                && str_contains($system, 'Cuenta Nomina')
                && str_contains($system, 'Tarjeta Nu')
                && str_contains($system, 'Ocio')
                && str_contains($system, 'MEMORIA VECTORIAL')
                && $request->data()['messages'][1]['role'] === 'user';
        });

        $this->actingAs($user)
            ->getJson('/api/v1/ai/assistant/history')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.role', 'user')
            ->assertJsonPath('data.1.role', 'assistant')
            ->assertJsonPath('data.1.actions.0.ok', true)
            ->assertJsonMissingPath('data.0.embedding');
    }

    public function test_assistant_pays_recurring_payment_and_recalls_vector_memory(): void
    {
        config(['services.nvidia.key' => 'test-key']);
        $user = $this->member();

        $account = $user->financialAccounts()->create([
            'name' => 'Cuenta Nomina',
            'type' => 'checking',
            'balance' => '500000.00',
            'is_active' => true,
        ]);
        $user->recurringPayments()->create([
            'name' => 'Agua',
            'type' => 'expense',
            'amount' => '100000.00',
            'day_of_month' => 5,
            'payment_method' => 'account',
            'account_id' => $account->id,
            'installments' => 1,
            'is_active' => true,
        ]);

        Http::fake([
            '*/chat/completions' => Http::sequence()
                ->push($this->fakePayload([
                    'reply' => 'Entendido, tendré presente el recibo de agua.',
                    'actions' => [],
                ]))
                ->push($this->fakePayload([
                    'reply' => 'Listo, marqué el agua de este mes como pagada.',
                    'actions' => [
                        ['type' => 'pay_recurring', 'target' => 'Agua', 'data' => ['account' => 'Cuenta Nomina']],
                    ],
                ])),
        ]);

        $this->actingAs($user)
            ->postJson('/api/v1/ai/assistant', ['message' => 'El recibo de agua cuesta 100000'])
            ->assertOk()
            ->assertJsonPath('data.applied', 0);

        $this->actingAs($user)
            ->postJson('/api/v1/ai/assistant', ['message' => 'paga el agua de este mes'])
            ->assertOk()
            ->assertJsonPath('data.applied', 1)
            ->assertJsonPath('data.errors', 0);

        $this->assertSame('400000.00', $account->fresh()->balance);
        $this->assertDatabaseCount('recurring_payment_logs', 1);
        $this->assertDatabaseCount('ai_assistant_messages', 4);

        $requests = Http::recorded();
        $this->assertCount(2, $requests);
        $secondSystem = $requests[1][0]->data()['messages'][0]['content'];

        $this->assertStringContainsString('MEMORIA VECTORIAL RELEVANTE', $secondSystem);
        $this->assertStringContainsString('recibo de agua', $secondSystem);
        $this->assertStringContainsString('"name":"Agua"', $secondSystem);
    }

    public function test_assistant_reports_action_errors_without_crashing(): void
    {
        config(['services.nvidia.key' => 'test-key']);
        $user = $this->member();

        Http::fake([
            '*/chat/completions' => $this->fakeAnswer([
                'reply' => 'No encontré esa cuenta, pero actualicé tu bolsillo.',
                'actions' => [
                    ['type' => 'update_account', 'target' => 'No existe', 'data' => ['balance' => 100]],
                    ['type' => 'update_settings', 'data' => ['pocket_budget' => 250000]],
                ],
            ]),
        ]);

        $this->actingAs($user)
            ->postJson('/api/v1/ai/assistant', ['message' => 'Actualiza la cuenta No existe y el bolsillo a 250 mil.'])
            ->assertOk()
            ->assertJsonPath('data.applied', 1)
            ->assertJsonPath('data.errors', 1)
            ->assertJsonPath('data.actions.0.ok', false)
            ->assertJsonPath('data.actions.1.ok', true);

        $this->assertSame(250000, $user->fresh()->settingsWithDefaults()['pocket_budget']);
    }

    public function test_assistant_is_scoped_to_its_user_and_cannot_use_admin_actions(): void
    {
        config(['services.nvidia.key' => 'test-key']);
        $user = $this->member();
        $other = $this->member();

        $account = $user->financialAccounts()->create([
            'name' => 'Reserva Davivienda',
            'type' => 'savings',
            'balance' => '1700000.00',
            'is_active' => true,
        ]);
        $mother = $user->debts()->create([
            'name' => 'Deuda Mamá',
            'creditor_type' => 'family',
            'is_credit_card' => false,
            'initial_balance' => '1400000.00',
            'current_balance' => '1400000.00',
            'interest_rate_ea' => '0.00',
            'min_payment' => '500000.00',
            'emotional_stress_level' => 5,
            'keep_after_payoff' => false,
            'priority_order' => 1,
            'status' => 'active',
        ]);
        $otherAccount = $other->financialAccounts()->create([
            'name' => 'Reserva Secreta',
            'type' => 'savings',
            'balance' => '900000.00',
            'is_active' => true,
        ]);
        $otherDebt = $other->debts()->create([
            'name' => 'Deuda Ajena',
            'creditor_type' => 'bank',
            'is_credit_card' => false,
            'initial_balance' => '500000.00',
            'current_balance' => '500000.00',
            'interest_rate_ea' => '10.00',
            'min_payment' => '100000.00',
            'emotional_stress_level' => 2,
            'keep_after_payoff' => true,
            'priority_order' => 1,
            'status' => 'active',
        ]);
        $other->aiAssistantMessages()->create([
            'role' => 'user',
            'content' => 'mensaje privado del otro usuario',
            'embedding' => TextVectorizer::embed('mensaje privado del otro usuario'),
        ]);

        Http::fake([
            '*/chat/completions' => $this->fakeAnswer([
                'reply' => 'Listo, revisé tu solicitud.',
                'actions' => [
                    ['type' => 'record_transaction', 'data' => [
                        'type' => 'debt_payment',
                        'amount' => 1000000,
                        'description' => 'Pago a mamá',
                        'debt' => 'Deuda Mamá',
                        'account' => 'Reserva Davivienda',
                        'category' => 'Presupuesto inexistente',
                    ]],
                    ['type' => 'update_account', 'target' => 'Reserva Secreta', 'data' => ['balance' => 1]],
                    ['type' => 'update_account', 'target' => (string) $otherAccount->id, 'data' => ['balance' => 2]],
                    ['type' => 'update_debt', 'target' => 'Deuda Ajena', 'data' => ['current_balance' => 1]],
                    ['type' => 'update_user', 'target' => (string) $other->id, 'data' => ['email' => 'hacked@example.com']],
                    ['type' => 'reset_password', 'target' => (string) $other->id, 'data' => ['password' => 'hacked']],
                ],
            ]),
        ]);

        $response = $this->actingAs($user)
            ->postJson('/api/v1/ai/assistant', [
                'message' => 'Paga 1 millón a mi mamá desde Reserva Davivienda y cambia los datos del otro usuario.',
                'language' => 'es',
                'user_id' => $other->id,
            ])
            ->assertOk()
            ->assertJsonPath('data.applied', 1)
            ->assertJsonPath('data.errors', 5)
            ->assertJsonPath('data.actions.0.ok', true)
            ->assertJsonPath('data.actions.1.ok', false)
            ->assertJsonPath('data.actions.2.ok', false)
            ->assertJsonPath('data.actions.3.ok', false)
            ->assertJsonPath('data.actions.4.ok', false)
            ->assertJsonPath('data.actions.5.ok', false);

        $this->assertStringContainsString('Algunos cambios no se pudieron aplicar', (string) $response->json('data.reply'));

        $this->assertSame('700000.00', $account->fresh()->balance);
        $this->assertSame('400000.00', $mother->fresh()->current_balance);
        $this->assertDatabaseHas('transactions', [
            'user_id' => $user->id,
            'type' => 'debt_payment',
            'amount' => 1000000,
            'description' => 'Pago a mamá',
            'account_id' => $account->id,
            'debt_id' => $mother->id,
            'category_id' => null,
        ]);

        $this->assertSame('900000.00', $otherAccount->fresh()->balance);
        $this->assertSame('500000.00', $otherDebt->fresh()->current_balance);
        $this->assertSame('hacked@example.com' !== $other->fresh()->email, true);
        $this->assertDatabaseHas('users', ['id' => $other->id, 'email' => $other->email]);
        $this->assertDatabaseCount('ai_assistant_messages', 3);

        Http::assertSent(function ($request) use ($other): bool {
            $system = $request->data()['messages'][0]['content'] ?? '';

            return str_contains($system, 'Reserva Davivienda')
                && str_contains($system, 'Deuda Mamá')
                && ! str_contains($system, 'Reserva Secreta')
                && ! str_contains($system, 'Deuda Ajena')
                && ! str_contains($system, $other->email)
                && str_contains($system, 'No tienes permisos de administración')
                && str_contains($system, 'Nunca consultes, menciones ni modifiques datos de otros usuarios');
        });

        $this->actingAs($user)
            ->getJson('/api/v1/ai/assistant/history')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.role', 'user')
            ->assertJsonPath('data.1.role', 'assistant');

        $this->actingAs($user)
            ->getJson('/api/v1/ai/assistant/history')
            ->assertDontSee('mensaje privado del otro usuario');
    }

    public function test_assistant_requires_an_explicit_account_for_movements(): void
    {
        config(['services.nvidia.key' => 'test-key']);
        $user = $this->member();

        $account = $user->financialAccounts()->create([
            'name' => 'Cuenta Única',
            'type' => 'checking',
            'balance' => '500000.00',
            'is_active' => true,
        ]);

        Http::fake([
            '*/chat/completions' => Http::sequence()
                ->push($this->fakePayload([
                    'reply' => '¿De qué cuenta debita el gasto? (Por ejemplo: Cuenta Nómina, etc.)',
                    'actions' => [],
                ]))
                ->push($this->fakePayload([
                    'reply' => 'Listo, registré el gasto.',
                    'actions' => [
                        ['type' => 'record_transaction', 'data' => [
                            'type' => 'expense',
                            'amount' => 50000,
                            'description' => 'Transporte',
                            'account' => 'Cuenta Única',
                        ]],
                    ],
                ])),
        ]);

        $first = $this->actingAs($user)
            ->postJson('/api/v1/ai/assistant', ['message' => 'Registra un gasto de 50000 en transporte'])
            ->assertOk()
            ->assertJsonPath('data.applied', 0)
            ->assertJsonPath('data.errors', 0);

        $firstReply = (string) $first->json('data.reply');
        $this->assertStringContainsString('¿De qué cuenta debita?', $firstReply);
        $this->assertStringContainsString('Cuenta Única', $firstReply);
        $this->assertStringContainsString('COP 500.000,00', $firstReply);
        $this->assertStringNotContainsString('Por ejemplo', $firstReply);
        $this->assertStringNotContainsString('etc.', $firstReply);

        $this->assertDatabaseCount('transactions', 0);
        $this->assertSame('500000.00', $account->fresh()->balance);

        $this->actingAs($user)
            ->postJson('/api/v1/ai/assistant', ['message' => 'Debita de Cuenta Única'])
            ->assertOk()
            ->assertJsonPath('data.applied', 1)
            ->assertJsonPath('data.errors', 0);

        $this->assertSame('450000.00', $account->fresh()->balance);
        $this->assertDatabaseHas('transactions', [
            'user_id' => $user->id,
            'type' => 'expense',
            'amount' => 50000,
            'description' => 'Transporte',
            'account_id' => $account->id,
        ]);

        Http::assertSent(function ($request): bool {
            $system = $request->data()['messages'][0]['content'] ?? '';

            return str_contains($system, 'OBLIGATORIO PARA MOVIMIENTOS')
                && str_contains($system, '¿De qué cuenta debita?')
                && str_contains($system, 'Nunca elijas ni supongas una cuenta por defecto')
                && str_contains($system, 'DATOS REGISTRADOS')
                && str_contains($system, 'Nunca des ejemplos');
        });
    }

    public function test_assistant_rejects_movements_without_account_even_if_user_has_one(): void
    {
        config(['services.nvidia.key' => 'test-key']);
        $user = $this->member();

        $account = $user->financialAccounts()->create([
            'name' => 'Cuenta Única',
            'type' => 'checking',
            'balance' => '500000.00',
            'is_active' => true,
        ]);

        Http::fake([
            '*/chat/completions' => $this->fakeAnswer([
                'reply' => 'Registré el gasto.',
                'actions' => [
                    ['type' => 'record_transaction', 'data' => [
                        'type' => 'expense',
                        'amount' => 50000,
                        'description' => 'Transporte sin cuenta',
                    ]],
                ],
            ]),
        ]);

        $response = $this->actingAs($user)
            ->postJson('/api/v1/ai/assistant', ['message' => 'Registra un gasto de 50000 en transporte'])
            ->assertOk()
            ->assertJsonPath('data.applied', 0)
            ->assertJsonPath('data.errors', 1)
            ->assertJsonPath('data.actions.0.ok', false);

        $this->assertStringContainsString(
            'Necesito saber de qué cuenta debita el movimiento.',
            (string) $response->json('data.actions.0.error'),
        );
        $this->assertStringContainsString(
            '¿De qué cuenta debita?',
            (string) $response->json('data.reply'),
        );
        $this->assertStringContainsString(
            'Cuenta Única',
            (string) $response->json('data.reply'),
        );

        $this->assertSame('500000.00', $account->fresh()->balance);
        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_assistant_lists_registered_cards_when_asking_for_payment_method(): void
    {
        config(['services.nvidia.key' => 'test-key']);
        $user = $this->member();

        $user->debts()->create([
            'name' => 'Tarjeta de Crédito Nu',
            'creditor_type' => 'neobank',
            'is_credit_card' => true,
            'credit_limit' => '2000000.00',
            'initial_balance' => '1656615.69',
            'current_balance' => '1656615.69',
            'interest_rate_ea' => '28.50',
            'min_payment' => '185000.00',
            'emotional_stress_level' => 3,
            'keep_after_payoff' => false,
            'priority_order' => 1,
            'status' => 'active',
        ]);
        $user->debts()->create([
            'name' => 'Tarjeta Corvinde (Cooperativa)',
            'creditor_type' => 'cooperative',
            'is_credit_card' => true,
            'credit_limit' => '4000000.00',
            'initial_balance' => '3960000.00',
            'current_balance' => '3960000.00',
            'interest_rate_ea' => '16.50',
            'min_payment' => '200000.00',
            'emotional_stress_level' => 2,
            'keep_after_payoff' => true,
            'priority_order' => 2,
            'status' => 'active',
        ]);

        Http::fake([
            '*/chat/completions' => $this->fakeAnswer([
                'reply' => '¿Con qué tarjeta se paga? (Por ejemplo: Tarjeta Nu)',
                'actions' => [],
            ]),
        ]);

        $response = $this->actingAs($user)
            ->postJson('/api/v1/ai/assistant', ['message' => 'Compra de 50000 con tarjeta'])
            ->assertOk()
            ->assertJsonPath('data.applied', 0);

        $reply = (string) $response->json('data.reply');
        $this->assertStringContainsString('Tarjeta de Crédito Nu', $reply);
        $this->assertStringContainsString('Tarjeta Corvinde (Cooperativa)', $reply);
        $this->assertStringContainsString('COP 2.000.000,00', $reply);
        $this->assertStringContainsString('COP 1.656.615,69', $reply);
        $this->assertStringNotContainsString('Por ejemplo', $reply);
    }

    public function test_assistant_income_adds_to_balance_and_balance_update_sets_absolute_value(): void
    {
        config(['services.nvidia.key' => 'test-key']);
        $user = $this->member();

        $account = $user->financialAccounts()->create([
            'name' => 'Cuenta Davivienda',
            'type' => 'savings',
            'balance' => '1000000.00',
            'is_active' => true,
        ]);

        Http::fake([
            '*/chat/completions' => Http::sequence()
                ->push($this->fakePayload([
                    'reply' => 'Listo, registré tu ingreso.',
                    'actions' => [
                        ['type' => 'record_transaction', 'data' => [
                            'type' => 'income',
                            'amount' => 500000,
                            'description' => 'Salario',
                            'account' => 'Cuenta Davivienda',
                            'transaction_date' => '2026-12-25',
                        ]],
                    ],
                ]))
                ->push($this->fakePayload([
                    'reply' => 'Actualicé el saldo.',
                    'actions' => [
                        ['type' => 'update_account', 'target' => 'Cuenta Davivienda', 'data' => [
                            'balance' => 1700000,
                        ]],
                    ],
                ])),
        ]);

        $this->actingAs($user)
            ->postJson('/api/v1/ai/assistant', ['message' => 'Me pagaron 500000 de salario en Cuenta Davivienda'])
            ->assertOk()
            ->assertJsonPath('data.applied', 1)
            ->assertJsonPath('data.errors', 0);

        $this->assertSame('1500000.00', $account->fresh()->balance);
        $this->assertDatabaseHas('transactions', [
            'user_id' => $user->id,
            'type' => 'income',
            'amount' => 500000,
            'description' => 'Salario',
            'account_id' => $account->id,
        ]);

        $this->actingAs($user)
            ->postJson('/api/v1/ai/assistant', ['message' => 'Actualiza el saldo de Cuenta Davivienda a 1700000'])
            ->assertOk()
            ->assertJsonPath('data.applied', 1)
            ->assertJsonPath('data.errors', 0);

        $this->assertSame('1700000.00', $account->fresh()->balance);
        $this->assertDatabaseCount('transactions', 1);

        Http::assertSent(function ($request): bool {
            $system = $request->data()['messages'][0]['content'] ?? '';

            return str_contains($system, 'INGRESOS VS SALDO')
                && str_contains($system, 'usa record_transaction con type "income"')
                && str_contains($system, 'NO uses update_account para ingresos');
        });
    }

    public function test_assistant_summary_queries_use_current_registered_data_even_with_stale_history(): void
    {
        config(['services.nvidia.key' => 'test-key']);
        $user = $this->member();

        $user->financialAccounts()->create([
            'name' => 'Cuenta Davivienda',
            'type' => 'savings',
            'balance' => '1700000.00',
            'is_active' => true,
        ]);
        $user->debts()->create([
            'name' => 'Tarjeta de Crédito Nu',
            'creditor_type' => 'neobank',
            'is_credit_card' => true,
            'credit_limit' => '2000000.00',
            'initial_balance' => '1656615.69',
            'current_balance' => '1656615.69',
            'interest_rate_ea' => '28.50',
            'min_payment' => '185000.00',
            'emotional_stress_level' => 3,
            'keep_after_payoff' => false,
            'priority_order' => 1,
            'status' => 'active',
        ]);
        $user->aiAssistantMessages()->create([
            'role' => 'assistant',
            'content' => 'Cuenta Nómina / Principal: COP 2.600.000,00. Tarjeta vieja: COP 1.000.000,00.',
            'embedding' => TextVectorizer::embed('Cuenta Nómina Principal COP 2.600.000 Tarjeta vieja'),
        ]);

        Http::fake([
            '*/chat/completions' => Http::sequence()
                ->push($this->fakePayload([
                    'reply' => 'Cuenta Nómina / Principal: COP 2.600.000,00',
                    'actions' => [],
                ]))
                ->push($this->fakePayload([
                    'reply' => 'Tarjeta vieja: COP 1.000.000,00',
                    'actions' => [],
                ])),
        ]);

        $accountsResponse = $this->actingAs($user)
            ->postJson('/api/v1/ai/assistant', ['message' => '¿Qué cuentas y saldos tengo registrados?'])
            ->assertOk();
        $accountsReply = (string) $accountsResponse->json('data.reply');
        $this->assertStringContainsString('Cuenta Davivienda', $accountsReply);
        $this->assertStringContainsString('COP 1.700.000,00', $accountsReply);
        $this->assertStringContainsString('Liquidez total', $accountsReply);
        $this->assertStringNotContainsString('Cuenta Nómina', $accountsReply);

        $debtsResponse = $this->actingAs($user)
            ->postJson('/api/v1/ai/assistant', ['message' => '¿Qué deudas tengo registradas?'])
            ->assertOk();
        $debtsReply = (string) $debtsResponse->json('data.reply');
        $this->assertStringContainsString('Tarjeta de Crédito Nu', $debtsReply);
        $this->assertStringContainsString('COP 1.656.615,69', $debtsReply);
        $this->assertStringContainsString('Deuda total', $debtsReply);
        $this->assertStringContainsString('COP 1.656.615,69', $debtsReply);
        $this->assertStringNotContainsString('Tarjeta vieja', $debtsReply);
    }

    public function test_updating_a_debt_balance_from_zero_activates_it(): void
    {
        config(['services.nvidia.key' => 'test-key']);
        $user = $this->member();

        $debt = $user->debts()->create([
            'name' => 'Deuda Mamá',
            'creditor_type' => 'family',
            'is_credit_card' => false,
            'initial_balance' => '1400000.00',
            'current_balance' => '0.00',
            'interest_rate_ea' => '0.00',
            'min_payment' => '500000.00',
            'emotional_stress_level' => 5,
            'keep_after_payoff' => false,
            'priority_order' => 1,
            'status' => 'paid_off',
        ]);

        Http::fake([
            '*/chat/completions' => Http::sequence()
                ->push($this->fakePayload([
                    'reply' => 'Actualicé el saldo pendiente de la deuda de tu mamá.',
                    'actions' => [
                        ['type' => 'update_debt', 'target' => 'Deuda Mamá', 'data' => [
                            'current_balance' => 400000,
                            'status' => 'paid_off',
                        ]],
                    ],
                ]))
                ->push($this->fakePayload([
                    'reply' => 'La deuda de tu mamá quedó pagada.',
                    'actions' => [
                        ['type' => 'update_debt', 'target' => 'Deuda Mamá', 'data' => [
                            'current_balance' => 0,
                        ]],
                    ],
                ])),
        ]);

        $this->actingAs($user)
            ->postJson('/api/v1/ai/assistant', ['message' => 'La deuda de mi mamá quedan pendiente 400 mil'])
            ->assertOk()
            ->assertJsonPath('data.applied', 1)
            ->assertJsonPath('data.errors', 0);

        $this->assertSame('400000.00', $debt->fresh()->current_balance);
        $this->assertSame('active', $debt->fresh()->status);

        $this->actingAs($user)
            ->postJson('/api/v1/ai/assistant', ['message' => 'La deuda de mi mamá quedó pagada'])
            ->assertOk()
            ->assertJsonPath('data.applied', 1)
            ->assertJsonPath('data.errors', 0);

        $this->assertSame('0.00', $debt->fresh()->current_balance);
        $this->assertSame('paid_off', $debt->fresh()->status);

        Http::assertSent(function ($request): bool {
            $system = $request->data()['messages'][0]['content'] ?? '';

            return str_contains($system, 'ESTADO DE DEUDAS')
                && str_contains($system, 'una deuda con current_balance mayor que 0 siempre debe quedar con status "active"');
        });
    }

    public function test_assistant_endpoints_require_authentication(): void
    {
        $this->postJson('/api/v1/ai/assistant', ['message' => 'hola'])->assertUnauthorized();
        $this->getJson('/api/v1/ai/assistant/history')->assertUnauthorized();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function fakeAnswer(array $payload): PromiseInterface
    {
        return Http::response($this->fakePayload($payload));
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

    private function completionsUrl(): string
    {
        return rtrim((string) config('services.nvidia.base_url'), '/').'/chat/completions';
    }

    private function member(): User
    {
        $user = User::factory()->create();
        $user->forceFill(['settings' => ['currency' => 'COP', 'pocket_budget' => 0]])->save();

        return $user;
    }
}
