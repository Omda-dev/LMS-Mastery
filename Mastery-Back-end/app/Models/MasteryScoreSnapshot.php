<?php

namespace App\Models;

use App\Enums\Enums\MasteryBandEnum;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Append-only daily history of a student's topic mastery, used to draw the
 * "am I improving?" trend. One row per mastery score per day.
 */
class MasteryScoreSnapshot extends Model
{
    use HasUuids;

    protected $fillable = [
        'mastery_score_id',
        'score',
        'band',
        'evidence_count',
        'captured_at',
    ];

    protected function casts(): array
    {
        return [
            'score' => 'decimal:2',
            'evidence_count' => 'integer',
            'band' => MasteryBandEnum::class,
            'captured_at' => 'date',
        ];
    }

    public function masteryScore(): BelongsTo
    {
        return $this->belongsTo(MasteryScore::class);
    }
}
