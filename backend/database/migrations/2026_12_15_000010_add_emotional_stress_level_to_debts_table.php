<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('debts', function (Blueprint $table) {
            $table->unsignedSmallInteger('emotional_stress_level')->default(1)->after('due_day');

            $table->index(['user_id', 'emotional_stress_level']);
        });
    }

    public function down(): void
    {
        Schema::table('debts', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'emotional_stress_level']);
            $table->dropColumn('emotional_stress_level');
        });
    }
};
