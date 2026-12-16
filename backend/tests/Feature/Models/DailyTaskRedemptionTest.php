<?php

namespace Tests\Feature\Models;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DailyTaskRedemptionTest extends TestCase
{
    use RefreshDatabase;

    public function test_daily_task_links_to_its_template_and_pillar(): void
    {
        $user = User::factory()->create();

        $pillar = $user->lifePillars()->create([
            'name' => 'Trabajo Core',
            'color_hex' => '#3B82F6',
            'icon' => 'briefcase',
            'weekly_target_minutes' => 2400,
        ]);

        $template = $user->scheduleTemplates()->create([
            'pillar_id' => $pillar->id,
            'title' => 'Trabajo - Bloque Deep Work 1',
            'day_of_week' => 1,
            'start_time' => '08:30',
            'end_time' => '12:30',
            'difficulty_level' => 2,
            'custom_points' => 25,
        ]);

        $task = $user->dailyTasks()->create([
            'template_id' => $template->id,
            'pillar_id' => $pillar->id,
            'title' => 'Trabajo - Bloque Deep Work 1',
            'task_date' => '2026-12-15',
            'start_time' => '08:30',
            'end_time' => '12:30',
            'difficulty_level' => 2,
            'points_value' => 25,
        ]);

        $this->assertSame('pending', $task->status);
        $this->assertNull($task->completed_at);
        $this->assertSame($template->id, $task->template->id);
        $this->assertSame($pillar->id, $task->pillar->id);
        $this->assertSame($user->id, $task->user->id);
        $this->assertTrue($template->dailyTasks()->whereKey($task->id)->exists());
    }

    public function test_reward_redemption_records_points_and_links_its_transaction(): void
    {
        $user = User::factory()->create();

        $reward = $user->rewards()->create([
            'title' => 'Salida social / Cita de fin de semana',
            'tier' => 'medium',
            'points_cost' => 900,
            'financial_cost' => '150000.00',
        ]);

        $transaction = $user->transactions()->create([
            'type' => 'expense',
            'amount' => '150000.00',
            'transaction_date' => '2026-12-15',
            'description' => 'Canje: Salida social',
        ]);

        $redemption = $user->rewardRedemptions()->create([
            'reward_id' => $reward->id,
            'transaction_id' => $transaction->id,
            'points_spent' => 900,
            'redeemed_at' => now(),
        ]);

        $this->assertSame('redeemed', $redemption->status);
        $this->assertSame(900, $redemption->points_spent);
        $this->assertSame($reward->id, $redemption->reward->id);
        $this->assertSame($transaction->id, $redemption->transaction->id);
        $this->assertSame($user->id, $redemption->user->id);
        $this->assertTrue($reward->redemptions()->whereKey($redemption->id)->exists());
    }
}
