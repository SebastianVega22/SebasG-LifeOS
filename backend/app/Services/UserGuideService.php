<?php

namespace App\Services;

use App\Models\User;
use App\Models\UserGuide;

final class UserGuideService
{
    /**
     * @return array<int, string>
     */
    public function allowedModules(): array
    {
        return array_values((array) config('modules.keys', ['finance', 'auto', 'calendar']));
    }

    /**
     * @param  array<int, string>  $modules
     */
    public function initialize(User $user, array $modules, string $defaultStatus = 'pending'): void
    {
        foreach ($this->normalize($modules) as $index => $module) {
            UserGuide::query()->firstOrCreate(
                ['user_id' => $user->id, 'module' => $module],
                [
                    'status' => $index === 0 && $defaultStatus === 'completed' ? 'completed' : $defaultStatus,
                    'completed_at' => $defaultStatus === 'completed' ? now() : null,
                ],
            );
        }
    }

    /**
     * Create pending guide rows for newly enabled modules, preserving existing progress.
     *
     * @param  array<int, string>  $previousModules
     * @param  array<int, string>  $currentModules
     */
    public function syncForModules(User $user, array $previousModules, array $currentModules): void
    {
        $newModules = array_values(array_diff($currentModules, $previousModules));
        $existing = UserGuide::query()->where('user_id', $user->id)->pluck('module')->all();

        foreach ($currentModules as $module) {
            if (in_array($module, $newModules, true) || ! in_array($module, $existing, true)) {
                UserGuide::query()->updateOrCreate(
                    ['user_id' => $user->id, 'module' => $module],
                    ['status' => 'pending', 'completed_at' => null],
                );
            }
        }

        // Remove guide rows for modules that are no longer enabled.
        $removed = array_values(array_diff($previousModules, $currentModules));

        if ($removed !== []) {
            UserGuide::query()->where('user_id', $user->id)->whereIn('module', $removed)->delete();
        }
    }

    public function updateStatus(User $user, string $module, string $status): UserGuide
    {
        if (! in_array($module, $this->allowedModules(), true)) {
            abort(404);
        }

        if (! in_array($status, ['pending', 'completed', 'skipped'], true)) {
            abort(422);
        }

        return UserGuide::query()->updateOrCreate(
            ['user_id' => $user->id, 'module' => $module],
            [
                'status' => $status,
                'completed_at' => $status === 'completed' ? now() : null,
            ],
        );
    }

    /**
     * @param  array<int, mixed>  $modules
     * @return array<int, string>
     */
    public function normalize(array $modules): array
    {
        $allowed = $this->allowedModules();

        $result = [];

        foreach ($modules as $module) {
            if (is_string($module) && in_array($module, $allowed, true) && ! in_array($module, $result, true)) {
                $result[] = $module;
            }
        }

        return $result;
    }
}
