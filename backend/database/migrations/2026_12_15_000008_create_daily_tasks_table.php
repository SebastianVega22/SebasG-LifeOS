<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('daily_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('template_id')->nullable()->constrained('schedule_templates')->nullOnDelete();
            $table->foreignId('pillar_id')->constrained('life_pillars')->cascadeOnDelete();
            $table->string('title');
            $table->date('task_date');
            $table->time('start_time')->nullable();
            $table->time('end_time')->nullable();
            $table->unsignedTinyInteger('difficulty_level');
            $table->unsignedInteger('points_value');
            $table->string('status', 20)->default('pending');
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'task_date']);
            $table->index(['user_id', 'status']);
            $table->unique(['user_id', 'task_date', 'title', 'start_time']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_tasks');
    }
};
