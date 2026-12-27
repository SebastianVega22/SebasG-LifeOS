<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->jsonb('enabled_modules')->default(DB::raw("'[\"finance\",\"auto\",\"calendar\"]'::jsonb"))->after('settings');
        });

        Schema::create('user_guides', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('module', 30);
            $table->string('status', 20)->default('pending');
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'module']);
        });

        // Existing accounts already configured their modules; mark all guides as completed.
        $userIds = DB::table('users')->pluck('id');
        $now = now();
        $rows = [];

        foreach ($userIds as $userId) {
            foreach (['finance', 'auto', 'calendar'] as $module) {
                $rows[] = [
                    'user_id' => $userId,
                    'module' => $module,
                    'status' => 'completed',
                    'completed_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        if ($rows !== []) {
            DB::table('user_guides')->insert($rows);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('user_guides');

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('enabled_modules');
        });
    }
};
