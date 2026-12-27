<?php

namespace App\Services;

use App\Models\MaintenanceLog;
use App\Models\User;
use App\Models\VehicleDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Permanently deletes an account and every personal record/file it owns.
 */
final class AccountDeletionService
{
    public function delete(User $user): void
    {
        $vehicleIds = $user->vehicles()->pluck('id')->all();

        DB::transaction(function () use ($user, $vehicleIds): void {
            // Delete stored files first so a database failure never leaves orphan references.
            foreach ($vehicleIds as $vehicleId) {
                Storage::disk('local')->deleteDirectory("vehicle-documents/{$vehicleId}");
                Storage::disk('local')->deleteDirectory("vehicle-maintenance/{$vehicleId}");
            }

            // Also remove any individual paths recorded in the database (covers legacy storage layouts).
            $documentPaths = VehicleDocument::query()
                ->whereHas('vehicle', fn ($query) => $query->where('user_id', $user->id))
                ->whereNotNull('file_path')
                ->pluck('file_path')
                ->filter()
                ->all();

            $maintenancePaths = MaintenanceLog::query()
                ->whereHas('vehicle', fn ($query) => $query->where('user_id', $user->id))
                ->whereNotNull('attachment_path')
                ->pluck('attachment_path')
                ->filter()
                ->all();

            $paths = array_values(array_unique(array_merge($documentPaths, $maintenancePaths)));

            if ($paths !== []) {
                Storage::disk('local')->delete($paths);
            }

            $user->notifications()->delete();
            $user->tokens()->delete();

            if (DB::getSchemaBuilder()->hasTable(config('session.table', 'sessions'))) {
                DB::table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
            }

            if (DB::getSchemaBuilder()->hasTable('password_reset_tokens')) {
                DB::table('password_reset_tokens')->where('email', $user->email)->delete();
            }

            // Revoke Telegram alert routing before the user row disappears.
            if ($user->telegram_chat_id !== null) {
                $user->forceFill([
                    'telegram_chat_id' => null,
                    'telegram_linked_at' => null,
                ])->save();
            }

            $user->delete();
        });
    }
}
