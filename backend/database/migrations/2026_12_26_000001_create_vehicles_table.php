<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vehicles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('brand', 80);
            $table->string('model', 80);
            $table->unsignedSmallInteger('year');
            $table->string('plate', 15);
            $table->string('plate_last_digit', 1);
            $table->string('vin', 64)->nullable();
            $table->string('engine_number', 64)->nullable();
            $table->decimal('engine_displacement', 8, 2)->nullable();
            $table->string('fuel_type', 30);
            $table->decimal('tank_capacity', 10, 2)->nullable();
            $table->string('volume_unit', 5)->default('gal');
            $table->decimal('current_odometer', 12, 2)->default(0);
            $table->string('city_pico_placa', 80)->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'plate']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vehicles');
    }
};
