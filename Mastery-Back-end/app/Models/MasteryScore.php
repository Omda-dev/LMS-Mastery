<?php

namespace App\Models;

use App\Enums\Enums\MasteryBandEnum;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MasteryScore extends Model
{
    use HasUuids;

    protected $fillable = [
        'student_id',
        'topic_id',
        'score',
        'band',
        'confidence',
        'evidence_count',
        'calculated_at',
    ];

    protected function casts(): array
    {
        return [
            'score' => 'decimal:2',
            'confidence' => 'decimal:4',
            'evidence_count' => 'integer',
            'band' => MasteryBandEnum::class,
            'calculated_at' => 'datetime',
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function topic(): BelongsTo
    {
        return $this->belongsTo(Topic::class);
    }

    public function evidences(): HasMany
    {
        return $this->hasMany(
            MasteryEvidence::class,
            'mastery_score_id'
        );
    }

    /**
     * Append-only daily history behind this score, used to draw the trend.
     */
    public function snapshots(): HasMany
    {
        return $this->hasMany(MasteryScoreSnapshot::class);
    }
}
