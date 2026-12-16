<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FinanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_summarizes_liquidity_flow_and_budgets(): void
    {
        $user = $this->userWithMoney();

        $this->actingAs($user)->getJson('/api/v1/finance/dashboard')
            ->assertOk()
            ->assertJsonPath('data.liquidity', '1000000.00')
            ->assertJsonPath('data.fixed_expenses', '50000.00')
            ->assertJsonPath('data.minimum_payments', '70000.00')
            ->assertJsonPath('data.free_cash_flow', '-120000.00')
            ->assertJsonPath('data.attack_power', '0.00')
            ->assertJsonPath('data.debt.count', 2)
            ->assertJsonPath('data.debt.total_balance', '400000.00')
            ->assertJsonPath('data.budgets.0.used_pct', 0)
            ->assertJsonPath('data.budgets.1.remaining', '200000.00');
    }

    public function test_income_updates_the_account_and_the_dashboard(): void
    {
        $user = $this->userWithMoney();
        $account = $user->financialAccounts()->firstOrFail();

        $this->actingAs($user)->postJson('/api/v1/finance/transactions', [
            'account_id' => $account->id,
            'type' => 'income',
            'amount' => 250000,
            'transaction_date' => now()->toDateString(),
            'description' => 'Salary',
        ])
            ->assertCreated()
            ->assertJsonPath('data.account.balance', '1250000.00');

        $this->actingAs($user)->getJson('/api/v1/finance/dashboard')
            ->assertOk()
            ->assertJsonPath('data.monthly_income', '250000.00')
            ->assertJsonPath('data.attack_power', '30000.00');
    }

    public function test_expense_requires_an_account(): void
    {
        $user = $this->userWithMoney();

        $this->actingAs($user)->postJson('/api/v1/finance/transactions', [
            'type' => 'expense',
            'amount' => 10000,
            'transaction_date' => now()->toDateString(),
            'description' => 'Coffee',
        ])->assertUnprocessable()->assertJsonValidationErrors(['account_id']);
    }

    public function test_debt_payment_reduces_the_balance_and_triggers_the_close_protocol(): void
    {
        $user = $this->userWithMoney();
        $debt = $user->debts()->where('name', 'Debt B')->firstOrFail();
        $account = $user->financialAccounts()->firstOrFail();

        $this->actingAs($user)->postJson('/api/v1/finance/transactions', [
            'account_id' => $account->id,
            'debt_id' => $debt->id,
            'type' => 'debt_payment',
            'amount' => 100000,
            'transaction_date' => now()->toDateString(),
            'description' => 'Final payment',
        ])
            ->assertCreated()
            ->assertJsonPath('data.debt.current_balance', '0.00')
            ->assertJsonPath('data.debt.status', 'paid_off')
            ->assertJsonPath('data.close_protocol_task.status', 'pending');

        $this->assertDatabaseHas('daily_tasks', [
            'user_id' => $user->id,
            'title' => 'Request payoff letter and cancel Debt B',
        ]);
    }

    public function test_debts_are_ranked_with_the_active_strategy(): void
    {
        $user = $this->userWithMoney();

        $this->actingAs($user)->getJson('/api/v1/finance/debts')
            ->assertOk()
            ->assertJsonPath('data.strategy', 'snowball')
            ->assertJsonPath('data.debts.0.name', 'Debt A')
            ->assertJsonPath('data.debts.0.projection_rank', 2)
            ->assertJsonPath('data.debts.1.name', 'Debt B')
            ->assertJsonPath('data.debts.1.projection_rank', 1);
    }

    public function test_projection_accepts_any_strategy_and_attack_power(): void
    {
        $user = $this->userWithMoney();

        $this->actingAs($user)
            ->getJson('/api/v1/finance/debts/projection?strategy=avalanche&attack_power=50000')
            ->assertOk()
            ->assertJsonPath('data.strategy', 'avalanche')
            ->assertJsonPath('data.attack_power', '50000.00')
            ->assertJsonPath('data.order.0.name', 'Debt B')
            ->assertJsonPath('data.order.0.interest_rate_ea', '30.00')
            ->assertJsonPath('data.paid_off', true);
    }

    public function test_close_protocol_closes_a_paid_product(): void
    {
        $user = $this->userWithMoney();
        $debt = $user->debts()->where('name', 'Debt B')->firstOrFail();
        $debt->update(['current_balance' => '0.00']);

        $this->actingAs($user)
            ->patchJson("/api/v1/finance/debts/{$debt->id}/close-protocol")
            ->assertOk()
            ->assertJsonPath('data.status', 'closed')
            ->assertJsonPath('data.close_protocol_task.status', 'pending');
    }

    public function test_close_protocol_rejects_products_with_balance(): void
    {
        $user = $this->userWithMoney();
        $debt = $user->debts()->where('name', 'Debt B')->firstOrFail();

        $this->actingAs($user)
            ->patchJson("/api/v1/finance/debts/{$debt->id}/close-protocol")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['debt']);
    }

    public function test_a_user_can_create_and_update_a_debt(): void
    {
        $user = $this->userWithMoney();

        $created = $this->actingAs($user)->postJson('/api/v1/finance/debts', [
            'name' => 'Informal loan',
            'creditor_type' => 'informal',
            'current_balance' => 250000,
            'interest_rate_ea' => 0,
            'min_payment' => 50000,
            'emotional_stress_level' => 5,
            'keep_after_payoff' => false,
        ])->assertCreated()
            ->assertJsonPath('data.current_balance', '250000.00')
            ->assertJsonPath('data.emotional_stress_level', 5);

        $this->actingAs($user)->patchJson('/api/v1/finance/debts/'.$created->json('data.id'), [
            'current_balance' => 150000,
        ])->assertOk()->assertJsonPath('data.current_balance', '150000.00');
    }

    public function test_finance_endpoints_require_authentication(): void
    {
        $this->getJson('/api/v1/finance/dashboard')->assertUnauthorized();
        $this->getJson('/api/v1/finance/debts')->assertUnauthorized();
        $this->getJson('/api/v1/finance/transactions')->assertUnauthorized();
    }

    private function userWithMoney(): User
    {
        $user = User::factory()->create();
        $user->forceFill(['settings' => [
            'currency' => 'COP',
            'pocket_budget' => 100000,
            'debt_strategy' => 'snowball',
        ]])->save();

        $user->financialAccounts()->create([
            'name' => 'Main account',
            'type' => 'checking',
            'balance' => '1000000.00',
        ]);

        $user->budgetCategories()->create([
            'name' => 'Fixed costs',
            'type' => 'fixed_expense',
            'monthly_limit' => '50000.00',
            'alert_pct' => 80,
        ]);

        $user->budgetCategories()->create([
            'name' => 'Leisure',
            'type' => 'leisure_rewards',
            'monthly_limit' => '200000.00',
            'alert_pct' => 80,
        ]);

        $user->debts()->create([
            'name' => 'Debt A',
            'creditor_type' => 'bank',
            'initial_balance' => '300000.00',
            'current_balance' => '300000.00',
            'interest_rate_ea' => '10.00',
            'min_payment' => '50000.00',
            'emotional_stress_level' => 2,
            'keep_after_payoff' => true,
            'priority_order' => 1,
            'status' => 'active',
        ]);

        $user->debts()->create([
            'name' => 'Debt B',
            'creditor_type' => 'neobank',
            'initial_balance' => '100000.00',
            'current_balance' => '100000.00',
            'interest_rate_ea' => '30.00',
            'min_payment' => '20000.00',
            'emotional_stress_level' => 5,
            'keep_after_payoff' => false,
            'priority_order' => 2,
            'status' => 'active',
        ]);

        $user->lifePillars()->create([
            'name' => 'Finance & planning',
            'color_hex' => '#64748B',
            'icon' => 'wallet',
            'weekly_target_minutes' => 60,
        ]);

        return $user;
    }
}
