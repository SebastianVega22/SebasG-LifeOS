<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InvestmentsAndRecommendationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_cdt_investment_calculates_annual_compounding_and_target_time(): void
    {
        $user = $this->member();

        $response = $this->actingAs($user)
            ->postJson('/api/v1/finance/investments', [
                'name' => 'CDT Bancolombia',
                'type' => 'cdt',
                'principal' => 1000000,
                'annual_rate' => 12,
                'term_months' => 12,
                'target_amount' => 1500000,
                'start_date' => '2026-01-01',
            ])
            ->assertCreated()
            ->assertJsonPath('data.type', 'cdt')
            ->assertJsonPath('data.calculations.invested', '1000000.00')
            ->assertJsonPath('data.calculations.annual_return_amount', '120000.00')
            ->assertJsonPath('data.calculations.projected_value_1y', '1120000.00')
            ->assertJsonPath('data.calculations.projected_value_3y', '1404928.00')
            ->assertJsonPath('data.calculations.projected_value_5y', '1762341.68')
            ->assertJsonPath('data.calculations.term_value', '1120000.00')
            ->assertJsonPath('data.calculations.total_interest', '120000.00')
            ->assertJsonPath('data.calculations.target_amount', '1500000.00')
            ->assertJsonPath('data.calculations.time_to_target_months', 43);

        $investmentId = (int) $response->json('data.id');

        $this->actingAs($user)
            ->deleteJson('/api/v1/finance/investments/'.$investmentId)
            ->assertNoContent();
        $this->assertDatabaseCount('investments', 0);
    }

    public function test_stocks_investment_calculates_value_dividends_and_projection(): void
    {
        $user = $this->member();

        $response = $this->actingAs($user)
            ->postJson('/api/v1/finance/investments', [
                'name' => 'Ecopetrol',
                'type' => 'stocks',
                'quantity' => 100,
                'purchase_price' => 2000,
                'current_price' => 2500,
                'annual_dividend' => 150,
                'expected_growth_rate' => 8,
            ])
            ->assertCreated()
            ->assertJsonPath('data.calculations.invested', '200000.00')
            ->assertJsonPath('data.calculations.current_value', '250000.00')
            ->assertJsonPath('data.calculations.unrealized_gain', '50000.00')
            ->assertJsonPath('data.calculations.unrealized_pct', 25)
            ->assertJsonPath('data.calculations.annual_dividends', '15000.00')
            ->assertJsonPath('data.calculations.dividend_yield_pct', 6)
            ->assertJsonPath('data.calculations.annual_return_pct', 14)
            ->assertJsonPath('data.calculations.annual_return_amount', '35000.00')
            ->assertJsonPath('data.calculations.projected_value_1y', '285000.00');

        $this->assertNull($response->json('data.calculations.time_to_target_months'));
    }

    public function test_etf_investment_subtracts_expense_ratio_from_return(): void
    {
        $user = $this->member();

        $this->actingAs($user)
            ->postJson('/api/v1/finance/investments', [
                'name' => 'ETF Global',
                'type' => 'etf',
                'units' => 10,
                'purchase_price' => 100000,
                'current_price' => 110000,
                'expected_return_rate' => 10,
                'expense_ratio' => 1.5,
            ])
            ->assertCreated()
            ->assertJsonPath('data.calculations.invested', '1000000.00')
            ->assertJsonPath('data.calculations.current_value', '1100000.00')
            ->assertJsonPath('data.calculations.unrealized_pct', 10)
            ->assertJsonPath('data.calculations.annual_cost', '16500.00')
            ->assertJsonPath('data.calculations.annual_return_pct', 8.5)
            ->assertJsonPath('data.calculations.annual_return_amount', '93500.00')
            ->assertJsonPath('data.calculations.projected_value_1y', '1193500.00');
    }

    public function test_investments_are_private_to_each_user(): void
    {
        $owner = $this->member();
        $other = $this->member();

        $id = (int) $this->actingAs($owner)
            ->postJson('/api/v1/finance/investments', [
                'name' => 'CDT',
                'type' => 'cdt',
                'principal' => 500000,
                'annual_rate' => 10,
            ])
            ->assertCreated()
            ->json('data.id');

        $this->actingAs($other)
            ->getJson('/api/v1/finance/investments')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->actingAs($other)
            ->deleteJson('/api/v1/finance/investments/'.$id)
            ->assertNotFound();

        $this->actingAs($owner)
            ->getJson('/api/v1/finance/investments')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.current_value', '500000.00');
    }

    public function test_recommendations_update_when_balances_and_investments_change(): void
    {
        $user = $this->member();
        $account = $user->financialAccounts()->create([
            'name' => 'Cuenta Nómina',
            'type' => 'checking',
            'balance' => '100000.00',
            'is_active' => true,
        ]);
        $user->budgetCategories()->create([
            'name' => 'Ocio',
            'type' => 'leisure_rewards',
            'monthly_limit' => '300000.00',
            'alert_pct' => 80,
        ]);
        $user->debts()->create([
            'name' => 'Tarjeta Nu',
            'creditor_type' => 'neobank',
            'is_credit_card' => true,
            'credit_limit' => '2000000.00',
            'initial_balance' => '1500000.00',
            'current_balance' => '1500000.00',
            'interest_rate_ea' => '28.50',
            'min_payment' => '185000.00',
            'emotional_stress_level' => 3,
            'keep_after_payoff' => false,
            'priority_order' => 1,
            'status' => 'active',
        ]);

        $before = $this->actingAs($user)
            ->getJson('/api/v1/finance/recommendations')
            ->assertOk();

        $beforeCodes = array_column($before->json('data.recommendations'), 'code');
        $this->assertContains('no_monthly_income', $beforeCodes);
        $this->assertContains('negative_cash_flow', $beforeCodes);
        $this->assertContains('highest_rate_debt', $beforeCodes);
        $this->assertContains('credit_card_utilization', $beforeCodes);
        $this->assertContains('low_liquidity', $beforeCodes);
        $this->assertSame('100000.00', $before->json('data.metrics.liquidity'));

        $this->actingAs($user)
            ->postJson('/api/v1/finance/transactions', [
                'type' => 'income',
                'amount' => 3000000,
                'transaction_date' => now()->toDateString(),
                'description' => 'Salario',
                'account_id' => $account->id,
            ])
            ->assertCreated();

        $this->actingAs($user)
            ->postJson('/api/v1/finance/investments', [
                'name' => 'CDT',
                'type' => 'cdt',
                'principal' => 500000,
                'annual_rate' => 10,
                'term_months' => 12,
            ])
            ->assertCreated();

        $after = $this->actingAs($user)
            ->getJson('/api/v1/finance/recommendations')
            ->assertOk();

        $afterCodes = array_column($after->json('data.recommendations'), 'code');
        $this->assertNotContains('no_monthly_income', $afterCodes);
        $this->assertNotContains('negative_cash_flow', $afterCodes);
        $this->assertContains('surplus_capacity', $afterCodes);
        $this->assertContains('investment_portfolio', $afterCodes);
        $this->assertSame('500000.00', $after->json('data.metrics.investments_current_value'));
        $this->assertSame('50000.00', $after->json('data.metrics.investments_annual_return'));
        $this->assertNotEmpty($after->json('data.generated_at'));
    }

    public function test_investment_and_recommendation_endpoints_require_authentication(): void
    {
        $this->getJson('/api/v1/finance/investments')->assertUnauthorized();
        $this->postJson('/api/v1/finance/investments', [])->assertUnauthorized();
        $this->getJson('/api/v1/finance/recommendations')->assertUnauthorized();
    }

    private function member(): User
    {
        $user = User::factory()->create();
        $user->forceFill(['settings' => ['currency' => 'COP', 'pocket_budget' => 0]])->save();

        return $user;
    }
}
