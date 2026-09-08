<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AssessmentBlueprintRow extends Model
{
    use HasUuids;

    protected $fillable = ['blueprint_id', 'topic_id', 'weight_percentage', 'easy_count', 'medium_count', 'hard_count', 'session_ids'];

    protected $casts = [
        'weight_percentage' => 'decimal:2',
        'session_ids' => 'array',
    ];

    public function blueprint(): BelongsTo
    {
        return $this->belongsTo(AssessmentBlueprint::class, 'blueprint_id');
    }

    public function topic(): BelongsTo
    {
        return $this->belongsTo(Topic::class);
    }
}
