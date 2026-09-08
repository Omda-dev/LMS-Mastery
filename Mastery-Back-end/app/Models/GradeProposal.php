<?php

namespace App\Models;

use App\Enums\GradeProposalStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GradeProposal extends Model
{
    use \Illuminate\Database\Eloquent\Concerns\HasUuids;

    protected $fillable = [
        'attempt_answer_id',
        'model_version',
        'proposed_marks',
        'confidence',
        'justification',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'status' => GradeProposalStatus::class,
            'proposed_marks' => 'decimal:2',
            'confidence' => 'decimal:6',
        ];
    }

    public function answer(): BelongsTo
    {
        return $this->belongsTo(
            AttemptAnswer::class,
            'attempt_answer_id'
        );
    }

    public function decisions(): HasMany
    {
        return $this->hasMany(
            GradeProposalDecision::class,
            'proposal_id'
        );
    }
}
