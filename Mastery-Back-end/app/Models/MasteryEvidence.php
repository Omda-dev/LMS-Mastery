<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MasteryEvidence extends Model
{
    use HasUuids;

    protected $table = 'mastery_evidences';

    protected $fillable = [
        'student_id',
        'topic_id',
        'mastery_score_id',
        'attempt_answer_id',
        'raw_score',
        'difficulty_weight',
        'recency_weight',
        'observation_weight',
        'contribution_weight',
        'observed_at',
    ];

    protected function casts(): array
    {
        return [
            'raw_score' => 'decimal:4',
            'difficulty_weight' => 'decimal:4',
            'recency_weight' => 'decimal:4',
            'observation_weight' => 'decimal:4',
            'contribution_weight' => 'decimal:4',
            'observed_at' => 'datetime',
        ];
    }

    public function masteryScore(): BelongsTo
    {
        return $this->belongsTo(
            MasteryScore::class,
            'mastery_score_id'
        );
    }

    public function attemptAnswer(): BelongsTo
    {
        return $this->belongsTo(AttemptAnswer::class);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function topic(): BelongsTo
    {
        return $this->belongsTo(Topic::class);
    }
}
