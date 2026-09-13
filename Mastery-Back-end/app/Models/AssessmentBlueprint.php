<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AssessmentBlueprint extends Model
{
    use HasUuids;

    protected $fillable = [
        'assessment_id',
        'total_marks',
        'easy_mark_allocations',
        'medium_mark_allocations',
        'hard_mark_allocations',
    ];

    protected $casts = [
        'total_marks' => 'decimal:2',
        // Marks-architecture fix (Option C): each is the ordered list of
        // integer marks the AI's allocate-marks endpoint returned for that
        // difficulty bucket across the WHOLE blueprint — never a per-topic
        // value (assessment_blueprint_rows has no weighting concept since
        // 2026_09_11_000002_drop_topic_weight_and_personalization_columns.php)
        // and never written onto `questions`. Null when no allocation was
        // ever computed (legacy blueprints, or the allocator was
        // unreachable at save time) — DeterministicAssemblyService falls
        // back to today's behaviour in that case.
        'easy_mark_allocations' => 'array',
        'medium_mark_allocations' => 'array',
        'hard_mark_allocations' => 'array',
    ];

    public function assessment(): BelongsTo
    {
        return $this->belongsTo(Assessment::class);
    }

    public function rows(): HasMany
    {
        return $this->hasMany(AssessmentBlueprintRow::class, 'blueprint_id');
    }

    public function typeCounts(): HasMany
    {
        return $this->hasMany(AssessmentBlueprintTypeCount::class, 'blueprint_id');
    }
}
