<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('maintenance_items', function (Blueprint $table): void {
            $table->string('kind', 20)->default('part')->after('part_name');
        });

        Schema::table('maintenance_logs', function (Blueprint $table): void {
            $table->decimal('services_cost', 15, 2)->default(0)->after('parts_cost');
        });
    }

    public function down(): void
    {
        Schema::table('maintenance_items', function (Blueprint $table): void {
            $table->dropColumn('kind');
        });

        Schema::table('maintenance_logs', function (Blueprint $table): void {
            $table->dropColumn('services_cost');
        });
    }
};
