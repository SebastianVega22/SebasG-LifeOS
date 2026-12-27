<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;

/**
 * Logs internal diagnostics without letting a logging failure break the
 * user-facing request (for example, a temporarily unwritable log file).
 */
final class SafeLogger
{
    /**
     * @param  array<string, mixed>  $context
     */
    public static function warning(string $message, array $context = []): void
    {
        try {
            Log::warning($message, $context);
        } catch (\Throwable) {
            // Logging must never break the main flow.
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public static function error(string $message, array $context = []): void
    {
        try {
            Log::error($message, $context);
        } catch (\Throwable) {
            // Logging must never break the main flow.
        }
    }
}
