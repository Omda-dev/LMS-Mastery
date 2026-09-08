<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AssessmentBlueprint extends Model
{
    use HasUuids;

    protected $fillable = ['assessment_id', 'total_marks'];

    protected $casts = ['total_marks' => 'decimal:2'];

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
