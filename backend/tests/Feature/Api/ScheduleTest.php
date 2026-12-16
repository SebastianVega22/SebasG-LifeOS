<?php

namespace Tests\Feature\Api;

use App\Models\DailyTask;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ScheduleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-16 09:00:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_the_week_template_can_be_replaced(): void
    {
        $user = $this->userWithPillar();

        $this->actingAs($user)->postJson('/api/v1/schedule/week-template', [
            'blocks' => [
                [
                    'pillar_id' => $user->lifePillars()->firstOrFail()->id,
                    'title' => 'Deep work',
                    'day_of_week' => 3,
                    'start_time' => '08:00',
                    'end_time' => '10:00',
                    'difficulty_level' => 4,
                    'is_frog' => true,
                ],
            ],
        ])
            ->assertOk()
            ->assertJsonPath('data.0.title', 'Deep work')
            ->assertJsonPath('data.0.start_time', '08:00')
            ->assertJsonPath('data.0.is_frog', true)
            ->assertJsonPath('data.0.custom_points', null);

        $this->assertDatabaseHas('schedule_templates', [
            'user_id' => $user->id,
            'title' => 'Deep work',
            'is_frog' => true,
        ]);

        $this->actingAs($user)->getJson('/api/v1/schedule/week-template')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_the_week_template_requires_the_users_own_pillar(): void
    {
        $user = $this->userWithPillar();
        $other = $this->userWithPillar();

        $this->actingAs($user)->postJson('/api/v1/schedule/week-template', [
            'blocks' => [
                [
                    'pillar_id' => $other->lifePillars()->firstOrFail()->id,
                    'title' => 'Borrowed block',
                    'day_of_week' => 1,
                    'start_time' => '07:00',
                    'end_time' => '08:00',
                    'difficulty_level' => 1,
                ],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors(['blocks.0.pillar_id']);
    }

    public function test_daily_view_instantiates_tasks_from_the_template_once(): void
    {
        $user = $this->userWithPillar();

        $user->scheduleTemplates()->create([
            'pillar_id' => $user->lifePillars()->firstOrFail()->id,
            'title' => 'Workout',
            'day_of_week' => 3,
            'start_time' => '07:00',
            'end_time' => '08:00',
            'difficulty_level' => 2,
        ]);

        $this->actingAs($user)->getJson('/api/v1/schedule/daily/2026-12-16')
            ->assertOk()
            ->assertJsonPath('data.tasks.0.title', 'Workout')
            ->assertJsonPath('data.tasks.0.points_value', 25)
            ->assertJsonPath('data.tasks.0.status', 'pending')
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.can_check_in', true);

        $this->actingAs($user)->getJson('/api/v1/schedule/daily/2026-12-16')
            ->assertOk()
            ->assertJsonPath('data.total', 1);

        $this->assertDatabaseCount('daily_tasks', 1);
    }

    public function test_toggling_a_task_awards_points_and_refreshes_the_streak(): void
    {
        $user = $this->userWithPillar();
        $task = $this->taskFor($user);

        $this->actingAs($user)->postJson("/api/v1/schedule/daily/{$task->id}/toggle-check")
            ->assertOk()
            ->assertJsonPath('data.tasks.0.status', 'completed')
            ->assertJsonPath('data.completed', 1)
            ->assertJsonPath('data.points_earned', 25)
            ->assertJsonPath('data.wallet_points', 25)
            ->assertJsonPath('data.current_streak', 1);

        $this->assertDatabaseHas('daily_tasks', ['id' => $task->id, 'status' => 'completed']);

        $this->actingAs($user)->postJson("/api/v1/schedule/daily/{$task->id}/toggle-check")
            ->assertOk()
            ->assertJsonPath('data.tasks.0.status', 'pending')
            ->assertJsonPath('data.wallet_points', 0);
    }

    public function test_points_outside_the_grace_window_cannot_be_claimed(): void
    {
        $user = $this->userWithPillar();
        $task = $this->taskFor($user);
        $task->update(['task_date' => '2026-12-14']);

        $this->actingAs($user)->postJson("/api/v1/schedule/daily/{$task->id}/toggle-check")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['task']);
    }

    public function test_yesterday_is_still_allowed_inside_the_grace_window(): void
    {
        $user = $this->userWithPillar();
        $task = $this->taskFor($user);
        $task->update(['task_date' => '2026-12-15']);

        $this->actingAs($user)->postJson("/api/v1/schedule/daily/{$task->id}/toggle-check")
            ->assertOk()
            ->assertJsonPath('data.tasks.0.status', 'completed');
    }

    public function test_a_user_cannot_toggle_another_users_task(): void
    {
        $user = $this->userWithPillar();
        $other = $this->userWithPillar();
        $task = $this->taskFor($other);

        $this->actingAs($user)->postJson("/api/v1/schedule/daily/{$task->id}/toggle-check")
            ->assertNotFound();
    }

    private function userWithPillar(): User
    {
        $user = User::factory()->create();
        $user->lifePillars()->create([
            'name' => 'Health',
            'color_hex' => '#22C55E',
            'icon' => 'heart',
            'weekly_target_minutes' => 180,
        ]);

        return $user;
    }

    private function taskFor(User $user): DailyTask
    {
        return $user->dailyTasks()->create([
            'pillar_id' => $user->lifePillars()->firstOrFail()->id,
            'title' => 'Workout',
            'task_date' => '2026-12-16',
            'start_time' => '07:00',
            'end_time' => '08:00',
            'difficulty_level' => 2,
            'points_value' => 25,
        ]);
    }
}
