<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tire_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vehicle_id')->constrained()->cascadeOnDelete();
            $table->string('brand', 80)->nullable();
            $table->string('reference', 80)->nullable();
            $table->string('size', 40)->nullable();
            $table->string('action', 20);
            $table->date('date');
            $table->decimal('odometer', 12, 2);
            $table->decimal('cost', 15, 2)->default(0);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['vehicle_id', 'date']);
            $table->index(['vehicle_id', 'action']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tire_logs');
    }
};
