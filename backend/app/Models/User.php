<?php

namespace App\Models;

use App\Enums\UserRole;
use App\Notifications\ResetPasswordNotification;
use App\Support\SettingsDefaults;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable([
    'name',
    'email',
    'password',
    'role',
    'is_active',
    'settings',
    'telegram_chat_id',
    'telegram_linked_at',
    'terms_accepted_at',
    'privacy_policy_accepted_at',
    'legal_version',
    'enabled_modules',
])]
#[Hidden(['password', 'remember_token', 'telegram_chat_id'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
            'is_active' => 'boolean',
            'settings' => 'array',
            'telegram_linked_at' => 'datetime',
            'terms_accepted_at' => 'datetime',
            'privacy_policy_accepted_at' => 'datetime',
            'enabled_modules' => 'array',
        ];
    }

    /**
     * @return array<int, string>
     */
    public function enabledModules(): array
    {
        $allowed = (array) config('modules.keys', ['finance', 'auto', 'calendar']);
        $modules = $this->enabled_modules;

        if (! is_array($modules) || $modules === []) {
            return $allowed;
        }

        $ordered = array_values(array_intersect($allowed, array_values(array_filter(
            $modules,
            fn ($module): bool => is_string($module),
        ))));

        // Preserve the user's chosen order.
        return array_values(array_intersect(
            array_values(array_filter($modules, fn ($module): bool => in_array($module, $allowed, true))),
            $ordered,
        ));
    }

    public function hasModule(string $module): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        return in_array($module, $this->enabledModules(), true);
    }

    public function guides(): HasMany
    {
        return $this->hasMany(UserGuide::class);
    }

    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPasswordNotification($token));
    }

    public function isSuperAdmin(): bool
    {
        return $this->role === UserRole::SuperAdmin;
    }

    public function isActive(): bool
    {
        return (bool) ($this->is_active ?? true);
    }

    /**
     * User settings merged over the application defaults.
     *
     * @return array<string, mixed>
     */
    public function settingsWithDefaults(): array
    {
        return SettingsDefaults::merge(SettingsDefaults::all(), $this->settings ?? []);
    }

    public function financialAccounts(): HasMany
    {
        return $this->hasMany(FinancialAccount::class);
    }

    public function budgetCategories(): HasMany
    {
        return $this->hasMany(BudgetCategory::class);
    }

    public function debts(): HasMany
    {
        return $this->hasMany(Debt::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function lifePillars(): HasMany
    {
        return $this->hasMany(LifePillar::class);
    }

    public function scheduleTemplates(): HasMany
    {
        return $this->hasMany(ScheduleTemplate::class);
    }

    public function rewards(): HasMany
    {
        return $this->hasMany(Reward::class);
    }

    public function dailyTasks(): HasMany
    {
        return $this->hasMany(DailyTask::class);
    }

    public function rewardRedemptions(): HasMany
    {
        return $this->hasMany(RewardRedemption::class);
    }

    public function aiAnalyses(): HasMany
    {
        return $this->hasMany(AiAnalysis::class);
    }

    public function aiAssistantMessages(): HasMany
    {
        return $this->hasMany(AiAssistantMessage::class);
    }

    public function installmentPlans(): HasMany
    {
        return $this->hasMany(InstallmentPlan::class);
    }

    public function recurringPayments(): HasMany
    {
        return $this->hasMany(RecurringPayment::class);
    }

    public function recurringPaymentLogs(): HasMany
    {
        return $this->hasMany(RecurringPaymentLog::class);
    }

    public function investments(): HasMany
    {
        return $this->hasMany(Investment::class);
    }

    public function vehicles(): HasMany
    {
        return $this->hasMany(Vehicle::class);
    }
}
