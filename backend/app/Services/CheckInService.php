<?php

namespace App\Services;

use App\Models\DailyTask;
use App\Models\User;
use App\Support\CacheKeys;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * Daily task instantiation and check-in rules: grace window, points and streaks.
 */
final class CheckInService
{
    /**
     * @return array<string, mixed>
     */
    public function day(User $user, string $date): array
    {
        $tasks = $this->ensureDay($user, $date);

        return $this->summarize($user, $date, $tasks);
    }

    /**
     * @return array<string, mixed>
     */
    public function toggle(User $user, DailyTask $task): array
    {
        $date = $task->task_date->toDateString();
        $settings = $user->settingsWithDefaults();

        $this->ensureWithinWindow($date, $settings);

        if ($task->status === 'completed') {
            $task->forceFill(['status' => 'pending', 'completed_at' => null])->save();
            $user->forceFill([
                'wallet_points' => max(0, (int) $user->wallet_points - (int) $task->points_value),
            ])->save();
        } else {
            $task->forceFill(['status' => 'completed', 'completed_at' => now()])->save();

            $awarded = (int) round($task->points_value * $this->multiplier($user, $settings));

            $user->forceFill(['wallet_points' => (int) $user->wallet_points + $awarded])->save();
        }

        $this->refreshStreak($user, $date, $settings);
        CacheKeys::forgetSchedule($user->id, $date);

        $tasks = $user->dailyTasks()->with(['pillar', 'template'])->where('task_date', $date)->get();

        return $this->summarize($user, $date, $tasks);
    }

    /**
     * @return Collection<int, DailyTask>
     */
    public function ensureDay(User $user, string $date): Collection
    {
        $day = Carbon::parse($date);
        $settings = $user->settingsWithDefaults();
        $pointsByLevel = $settings['points_by_level'] ?? [];

        $templates = $user->scheduleTemplates()
            ->where('day_of_week', $day->dayOfWeek)
            ->where('is_active', true)
            ->orderBy('start_time')
            ->get();

        foreach ($templates as $template) {
            $user->dailyTasks()->firstOrCreate(
                [
                    'task_date' => $date,
                    'title' => $template->title,
                    'start_time' => $template->start_time,
                ],
                [
                    'template_id' => $template->id,
                    'pillar_id' => $template->pillar_id,
                    'end_time' => $template->end_time,
                    'difficulty_level' => $template->difficulty_level,
                    'points_value' => $template->custom_points
                        ?? (int) ($pointsByLevel[$template->difficulty_level - 1] ?? 10),
                    'status' => 'pending',
                ],
            );
        }

        $tasks = $user->dailyTasks()
            ->with(['pillar', 'template'])
            ->where('task_date', $date)
            ->orderBy('start_time')
            ->orderBy('id')
            ->get();

        return $tasks;
    }

    /**
     * @param  Collection<int, DailyTask>  $tasks
     * @return array<string, mixed>
     */
    public function summarize(User $user, string $date, Collection $tasks): array
    {
        $settings = $user->settingsWithDefaults();
        $total = $tasks->count();
        $completed = $tasks->where('status', 'completed')->count();
        $pointsEarned = (int) $tasks->where('status', 'completed')->sum('points_value');
        $targetDays = (int) ($settings['streak']['days'] ?? 7);
        $multiplier = (float) ($settings['streak']['multiplier'] ?? 1.0);

        return [
            'date' => $date,
            'tasks' => $tasks->map(fn (DailyTask $task): array => [
                'id' => $task->id,
                'title' => $task->title,
                'start_time' => $task->start_time,
                'end_time' => $task->end_time,
                'difficulty_level' => $task->difficulty_level,
                'points_value' => $task->points_value,
                'status' => $task->status,
                'completed_at' => $task->completed_at?->toIso8601String(),
                'is_frog' => $task->template?->is_frog ?? false,
                'pillar' => $task->pillar === null ? null : [
                    'id' => $task->pillar->id,
                    'name' => $task->pillar->name,
                    'color_hex' => $task->pillar->color_hex,
                    'icon' => $task->pillar->icon,
                ],
            ])->all(),
            'completed' => $completed,
            'total' => $total,
            'completion_pct' => $total === 0 ? 0.0 : round($completed / $total * 100, 1),
            'points_earned' => $pointsEarned,
            'streak' => [
                'current' => (int) $user->current_streak,
                'longest' => (int) $user->longest_streak,
                'target_days' => $targetDays,
                'multiplier' => $multiplier,
                'is_active' => (int) $user->current_streak >= $targetDays,
            ],
            'grace_window' => $settings['grace_window'],
            'can_check_in' => $this->isWithinWindow($date, $settings),
        ];
    }

    private function ensureWithinWindow(string $date, array $settings): void
    {
        if (! $this->isWithinWindow($date, $settings)) {
            throw ValidationException::withMessages([
                'task' => 'This task is outside the check-in window.',
            ]);
        }
    }

    private function isWithinWindow(string $date, array $settings): bool
    {
        $today = now()->toDateString();

        if ($date === $today) {
            return true;
        }

        $grace = $settings['grace_window'] ?? [];
        $until = (string) ($grace['until'] ?? '00:00');

        return $date === now()->subDay()->toDateString()
            && (bool) ($grace['enabled'] ?? false)
            && now()->format('H:i') <= $until;
    }

    private function multiplier(User $user, array $settings): float
    {
        $targetDays = (int) ($settings['streak']['days'] ?? 7);

        if ($targetDays > 0 && (int) $user->current_streak >= $targetDays) {
            return (float) ($settings['streak']['multiplier'] ?? 1.0);
        }

        return 1.0;
    }

    private function refreshStreak(User $user, string $date, array $settings): void
    {
        $tasks = $user->dailyTasks()->where('task_date', $date)->get(['status']);

        if ($tasks->isEmpty()) {
            return;
        }

        $completion = $tasks->where('status', 'completed')->count() / $tasks->count() * 100;

        if ($completion < (float) ($settings['streak']['min_completion_pct'] ?? 80)) {
            return;
        }

        if (! Cache::add("user:{$user->id}:streak:lock:{$date}", true, now()->addDays(2))) {
            return;
        }

        $lastKey = "user:{$user->id}:streak:last-date";
        $lastDate = Cache::get($lastKey);
        $previousDay = Carbon::parse($date)->subDay()->toDateString();

        $streak = $lastDate === $previousDay ? (int) $user->current_streak + 1 : 1;

        $user->forceFill([
            'current_streak' => $streak,
            'longest_streak' => max((int) $user->longest_streak, $streak),
        ])->save();

        Cache::put($lastKey, $date, now()->addDays(4));
    }
}
