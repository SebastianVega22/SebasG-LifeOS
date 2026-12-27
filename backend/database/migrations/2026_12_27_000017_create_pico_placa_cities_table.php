<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pico_placa_cities', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100);
            $table->string('slug', 100)->unique();
            $table->string('department', 100)->nullable();
            $table->string('timezone', 64)->default('America/Bogota');
            $table->jsonb('digits_by_weekday');
            $table->jsonb('active_hours')->default('{"start":"06:00","end":"20:30"}');
            $table->jsonb('holidays')->default('[]');
            $table->string('source_url', 255)->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->string('notes', 255)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::table('vehicles', function (Blueprint $table): void {
            $table->foreignId('pico_placa_city_id')
                ->nullable()
                ->after('city_pico_placa')
                ->constrained('pico_placa_cities')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('vehicles', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('pico_placa_city_id');
        });

        Schema::dropIfExists('pico_placa_cities');
    }
};
