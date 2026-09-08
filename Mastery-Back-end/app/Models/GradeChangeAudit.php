<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GradeChangeAudit extends Model
{
    use HasUuids;

    protected $fillable = [
        'attempt_id',
        'attempt_answer_id',
        'old_value',
        'new_value',
        'actor_id',
        'reason',
    ];

    protected $casts = [
        'old_value' => 'array',
        'new_value' => 'array',
    ];

    public function attempt(): BelongsTo
    {
        return $this->belongsTo(Attempt::class);
    }

    public function attemptAnswer(): BelongsTo
    {
        return $this->belongsTo(
            AttemptAnswer::class
        );
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'actor_id'
        );
    }
}