<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Blueprint extends Model
{
    use \Illuminate\Database\Eloquent\Concerns\HasUuids;

    protected $fillable = [
        'name',
        'total_marks',
        'status',
    ];

    public function topicRules(): HasMany
    {
        return $this->hasMany(BlueprintTopicRule::class);
    }

    public function difficultyRules(): HasMany
    {
        return $this->hasMany(BlueprintDifficultyRule::class);
    }

    public function typeRules(): HasMany
    {
        return $this->hasMany(BlueprintTypeRule::class);
    }

    public function assessments(): HasMany
    {
        return $this->hasMany(Assessment::class);
    }
}