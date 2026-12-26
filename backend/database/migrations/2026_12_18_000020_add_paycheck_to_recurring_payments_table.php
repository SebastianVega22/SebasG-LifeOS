<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recurring_payments', function (Blueprint $table): void {
            $table->unsignedTinyInteger('paycheck')->nullable()->after('day_of_month');
        });
    }

    public function down(): void
    {
        Schema::table('recurring_payments', function (Blueprint $table): void {
            $table->dropColumn('paycheck');
        });
    }
};
