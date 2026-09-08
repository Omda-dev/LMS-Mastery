<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttemptAnswerCriterion extends Model
{
    use \Illuminate\Database\Eloquent\Concerns\HasUuids;

    protected $fillable = [
        'attempt_answer_id',
        'rubric_criterion_id',
        'marks_awarded',
        'comment',
        'graded_by',
    ];

    protected function casts(): array
    {
        return [
            'marks_awarded' => 'decimal:2',
        ];
    }

    public function answer(): BelongsTo
    {
        return $this->belongsTo(
            AttemptAnswer::class,
            'attempt_answer_id'
        );
    }

    public function criterion(): BelongsTo
    {
        return $this->belongsTo(
            RubricCriterion::class,
            'rubric_criterion_id'
        );
    }

    public function grader(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'graded_by'
        );
    }
}