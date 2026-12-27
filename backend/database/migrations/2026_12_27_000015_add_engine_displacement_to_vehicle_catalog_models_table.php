<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vehicle_catalog_models', function (Blueprint $table): void {
            $table->unsignedInteger('engine_displacement')->nullable()->after('engine');
            $table->decimal('tank_capacity_gallons', 10, 2)->nullable()->after('tank_capacity');
        });
    }

    public function down(): void
    {
        Schema::table('vehicle_catalog_models', function (Blueprint $table): void {
            $table->dropColumn(['engine_displacement', 'tank_capacity_gallons']);
        });
    }
};
