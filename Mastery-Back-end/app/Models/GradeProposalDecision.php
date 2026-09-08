<?php

namespace App\Models;

use App\Enums\GradeProposalDecision as GradeProposalDecisionEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GradeProposalDecision extends Model
{
    use \Illuminate\Database\Eloquent\Concerns\HasUuids;

    protected $fillable = [
        'proposal_id',
        'decision',
        'final_marks',
        'adjustment',
        'decided_by',
        'decided_at',
        'reason',
    ];

    protected function casts(): array
    {
        return [
            'decision' => GradeProposalDecisionEnum::class,
            'final_marks' => 'decimal:2',
            'adjustment' => 'decimal:2',
            'decided_at' => 'datetime',
        ];
    }

    public function proposal(): BelongsTo
    {
        return $this->belongsTo(
            GradeProposal::class,
            'proposal_id'
        );
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'decided_by'
        );
    }
}
