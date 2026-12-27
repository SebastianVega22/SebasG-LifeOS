<?php

namespace App\Support;

use App\Enums\DebtStrategy;
use Illuminate\Support\Facades\Cache;

/**
 * Cache keys defined by the product spec. Every write invalidates the keys it
 * can affect so the UI never shows stale money or points.
 */
final class CacheKeys
{
    public const DASHBOARD_TTL = 300;

    public const PROJECTION_TTL = 300;

    public const TASKS_TTL = 300;

    public const WEEK_TTL = 3600;

    public static function dashboard(int $userId): string
    {
        return "user:{$userId}:dashboard:summary";
    }

    public static function projection(int $userId, string $strategy): string
    {
        return "user:{$userId}:debt:projection:{$strategy}";
    }

    public static function dailyTasks(int $userId, string $date): string
    {
        return "user:{$userId}:tasks:{$date}";
    }

    public static function weekTemplate(int $userId): string
    {
        return "user:{$userId}:schedule:week";
    }

    public static function rewards(int $userId): string
    {
        return "user:{$userId}:rewards:catalog";
    }

    public static function vehicles(int $userId): string
    {
        return "user:{$userId}:vehicles:list";
    }

    public static function vehicleOverview(int $userId, int $vehicleId): string
    {
        return "user:{$userId}:vehicle:{$vehicleId}:overview";
    }

    public static function forgetVehicles(int $userId): void
    {
        Cache::forget(self::vehicles($userId));
    }

    public static function forgetVehicle(int $userId, int $vehicleId): void
    {
        Cache::forget(self::vehicles($userId));
        Cache::forget(self::vehicleOverview($userId, $vehicleId));
    }

    public static function forgetFinance(int $userId): void
    {
        Cache::forget(self::dashboard($userId));

        foreach (DebtStrategy::values() as $strategy) {
            Cache::forget(self::projection($userId, $strategy));
        }

        Cache::forget(self::rewards($userId));
    }

    public static function forgetSchedule(int $userId, ?string $date = null): void
    {
        Cache::forget(self::weekTemplate($userId));

        if ($date !== null) {
            Cache::forget(self::dailyTasks($userId, $date));
        }
    }
}
