<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('debts', function (Blueprint $table) {
            $table->boolean('is_credit_card')->default(false)->after('creditor_type');
            $table->decimal('credit_limit', 15, 2)->nullable()->after('is_credit_card');
        });
    }

    public function down(): void
    {
        Schema::table('debts', function (Blueprint $table) {
            $table->dropColumn(['is_credit_card', 'credit_limit']);
        });
    }
};
