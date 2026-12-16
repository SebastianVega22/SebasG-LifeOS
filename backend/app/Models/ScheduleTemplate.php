<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'pillar_id',
    'title',
    'day_of_week',
    'start_time',
    'end_time',
    'difficulty_level',
    'custom_points',
    'is_frog',
    'is_active',
])]
class ScheduleTemplate extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'day_of_week' => 'integer',
            'difficulty_level' => 'integer',
            'custom_points' => 'integer',
            'is_frog' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function pillar(): BelongsTo
    {
        return $this->belongsTo(LifePillar::class, 'pillar_id');
    }

    public function dailyTasks(): HasMany
    {
        return $this->hasMany(DailyTask::class, 'template_id');
    }
}
