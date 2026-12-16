<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RewardsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_catalog_reports_points_and_leisure_budget(): void
    {
        $user = $this->userWithBudget(points: 100);

        $this->actingAs($user)->getJson('/api/v1/rewards/catalog')
            ->assertOk()
            ->assertJsonPath('data.wallet_points', 100)
            ->assertJsonPath('data.leisure_available', '200000.00')
            ->assertJsonPath('data.rewards.0.title', 'Cinema night')
            ->assertJsonPath('data.rewards.0.can_redeem', true)
            ->assertJsonPath('data.rewards.1.title', 'Weekend trip')
            ->assertJsonPath('data.rewards.1.can_redeem', false)
            ->assertJsonPath('data.rewards.1.missing', 'points');
    }

    public function test_redeeming_charges_points_and_records_the_expense(): void
    {
        $user = $this->userWithBudget(points: 100);

        $cinema = $user->rewards()->where('title', 'Cinema night')->firstOrFail();

        $this->actingAs($user)->postJson("/api/v1/rewards/redeem/{$cinema->id}")
            ->assertCreated()
            ->assertJsonPath('data.points_spent', 40)
            ->assertJsonPath('data.wallet_points', 60)
            ->assertJsonPath('data.transaction.amount', '50000.00')
            ->assertJsonPath('data.leisure_available', '150000.00');

        $this->assertDatabaseHas('reward_redemptions', [
            'user_id' => $user->id,
            'points_spent' => 40,
        ]);

        $this->assertDatabaseHas('transactions', [
            'user_id' => $user->id,
            'type' => 'expense',
            'amount' => 50000,
            'description' => 'Reward: Cinema night',
        ]);

        $this->assertDatabaseHas('financial_accounts', [
            'user_id' => $user->id,
            'balance' => 950000,
        ]);
    }

    public function test_redeeming_without_enough_points_is_rejected(): void
    {
        $user = $this->userWithBudget(points: 10);
        $cinema = $user->rewards()->where('title', 'Cinema night')->firstOrFail();

        $this->actingAs($user)->postJson("/api/v1/rewards/redeem/{$cinema->id}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['points']);
    }

    public function test_redeeming_without_leisure_budget_is_rejected(): void
    {
        $user = $this->userWithBudget(points: 10000);
        $trip = $user->rewards()->where('title', 'Weekend trip')->firstOrFail();

        $this->actingAs($user)->postJson("/api/v1/rewards/redeem/{$trip->id}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['budget']);
    }

    public function test_a_user_cannot_redeem_another_users_reward(): void
    {
        $user = $this->userWithBudget(points: 100);
        $other = $this->userWithBudget(points: 100);

        $this->actingAs($user)->postJson('/api/v1/rewards/redeem/'.$other->rewards()->firstOrFail()->id)
            ->assertNotFound();
    }

    private function userWithBudget(int $points): User
    {
        $user = User::factory()->create();
        $user->forceFill(['wallet_points' => $points])->save();

        $user->financialAccounts()->create([
            'name' => 'Main account',
            'type' => 'checking',
            'balance' => '1000000.00',
        ]);

        $user->budgetCategories()->create([
            'name' => 'Leisure',
            'type' => 'leisure_rewards',
            'monthly_limit' => '200000.00',
            'alert_pct' => 80,
        ]);

        $user->rewards()->create([
            'title' => 'Cinema night',
            'description' => 'Two tickets and snacks',
            'tier' => 'small',
            'points_cost' => 40,
            'financial_cost' => '50000.00',
        ]);

        $user->rewards()->create([
            'title' => 'Weekend trip',
            'description' => 'Two nights away',
            'tier' => 'major',
            'points_cost' => 5000,
            'financial_cost' => '800000.00',
        ]);

        return $user;
    }
}
