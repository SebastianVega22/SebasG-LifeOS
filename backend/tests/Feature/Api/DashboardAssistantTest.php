<?php

namespace Tests\Feature\Api;

use App\Models\User;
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
                        ['type' => 'pay_recurring', 'target' => 'Agua', 'data' => []],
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
