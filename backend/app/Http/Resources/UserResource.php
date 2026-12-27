<?php

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin User
 */
class UserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'role' => $this->role?->value ?? 'user',
            'is_active' => $this->isActive(),
            'wallet_points' => (int) $this->wallet_points,
            'current_streak' => (int) $this->current_streak,
            'longest_streak' => (int) $this->longest_streak,
            'needs_onboarding' => ! $this->financialAccounts()->exists()
                && ! $this->budgetCategories()->exists()
                && ! $this->debts()->exists(),
            'settings' => $this->settingsWithDefaults(),
            'modules' => $this->enabledModules(),
            'guides' => $this->guideStatuses(),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function guideStatuses(): array
    {
        $statuses = $this->guides()->pluck('status', 'module')->all();

        return collect($this->enabledModules())
            ->mapWithKeys(fn (string $module): array => [
                $module => $statuses[$module] ?? 'completed',
            ])
            ->all();
    }
}
