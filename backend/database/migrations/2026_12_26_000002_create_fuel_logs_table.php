<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fuel_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vehicle_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->decimal('odometer', 12, 2);
            $table->decimal('volume', 10, 3);
            $table->decimal('unit_price', 15, 2)->default(0);
            $table->decimal('total_cost', 15, 2);
            $table->boolean('is_full_tank')->default(true);
            $table->string('station', 120)->nullable();
            $table->string('fuel_grade', 30)->nullable();
            $table->string('source', 20)->default('app');
            $table->timestamps();

            $table->index(['vehicle_id', 'date']);
            $table->index(['vehicle_id', 'odometer']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fuel_logs');
    }
};
