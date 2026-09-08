<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class AssignmentTarget extends Model
{
    use HasUuids;

    protected $fillable = [
        'assignment_id',
        'target_type',
        'target_id',
    ];

    public function assignment(): BelongsTo
    {
        return $this->belongsTo(Assignment::class);
    }

    public function target(): MorphTo
    {
        return $this->morphTo();
    }
}