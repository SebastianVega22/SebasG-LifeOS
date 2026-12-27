<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vehicle_catalog_models', function (Blueprint $table) {
            $table->id();
            $table->string('brand', 80);
            $table->string('model', 80);
            $table->unsignedSmallInteger('year_from');
            $table->unsignedSmallInteger('year_to');
            $table->string('engine', 80)->nullable();
            $table->string('fuel_type', 30);
            $table->decimal('tank_capacity', 10, 2)->nullable();
            $table->timestamps();

            $table->unique(['brand', 'model', 'year_from', 'year_to']);
            $table->index(['brand', 'model', 'year_from']);
        });

        Schema::create('vehicle_catalog_specs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catalog_model_id')->constrained('vehicle_catalog_models')->cascadeOnDelete();
            $table->string('category', 50);
            $table->string('label', 150);
            $table->string('recommended_value', 255);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['catalog_model_id', 'category']);
        });

        Schema::create('vehicle_catalog_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catalog_model_id')->constrained('vehicle_catalog_models')->cascadeOnDelete();
            $table->string('title', 150);
            $table->string('category', 50)->nullable();
            $table->unsignedInteger('interval_km')->nullable();
            $table->unsignedSmallInteger('interval_months')->nullable();
            $table->timestamps();

            $table->index('catalog_model_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vehicle_catalog_rules');
        Schema::dropIfExists('vehicle_catalog_specs');
        Schema::dropIfExists('vehicle_catalog_models');
    }
};
