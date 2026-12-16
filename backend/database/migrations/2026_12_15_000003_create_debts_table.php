<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('debts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('creditor_type', 20);
            $table->decimal('initial_balance', 15, 2)->default(0);
            $table->decimal('current_balance', 15, 2)->default(0);
            $table->decimal('interest_rate_ea', 5, 2)->default(0);
            $table->decimal('min_payment', 15, 2)->default(0);
            $table->unsignedTinyInteger('due_day')->nullable();
            $table->boolean('is_flexible')->default(false);
            $table->boolean('keep_after_payoff')->default(false);
            $table->unsignedInteger('priority_order')->default(1);
            $table->string('status', 20)->default('active');
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index(['user_id', 'priority_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('debts');
    }
};
