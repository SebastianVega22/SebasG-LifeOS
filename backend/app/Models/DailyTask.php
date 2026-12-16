<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'template_id',
    'pillar_id',
    'title',
    'task_date',
    'start_time',
    'end_time',
    'difficulty_level',
    'points_value',
    'status',
    'completed_at',
])]
class DailyTask extends Model
{
    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'pending',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'task_date' => 'date',
            'difficulty_level' => 'integer',
            'points_value' => 'integer',
            'completed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(ScheduleTemplate::class, 'template_id');
    }

    public function pillar(): BelongsTo
    {
        return $this->belongsTo(LifePillar::class, 'pillar_id');
    }
}
