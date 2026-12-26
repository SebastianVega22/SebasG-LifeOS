<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('investments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('type', 16);
            $table->decimal('principal', 15, 2)->nullable();
            $table->decimal('annual_rate', 8, 4)->nullable();
            $table->unsignedSmallInteger('term_months')->nullable();
            $table->decimal('quantity', 18, 6)->nullable();
            $table->decimal('purchase_price', 15, 2)->nullable();
            $table->decimal('current_price', 15, 2)->nullable();
            $table->decimal('annual_dividend', 15, 2)->nullable();
            $table->decimal('expected_growth_rate', 8, 4)->nullable();
            $table->decimal('expected_return_rate', 8, 4)->nullable();
            $table->decimal('expense_ratio', 8, 4)->nullable();
            $table->decimal('target_amount', 15, 2)->nullable();
            $table->date('start_date')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('investments');
    }
};
