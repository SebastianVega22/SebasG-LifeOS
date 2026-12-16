<?php

namespace App\Models;

use App\Enums\DebtStrategy;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'raw_story',
    'summary_message',
    'recommended_method',
    'method_reason',
    'first_action',
    'extracted_payload',
    'is_applied',
])]
class AiAnalysis extends Model
{
    /**
     * The table only tracks when the analysis was generated.
     */
    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'recommended_method' => DebtStrategy::class,
            'extracted_payload' => 'array',
            'is_applied' => 'boolean',
            'created_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
