<?php

namespace App\Models;

use App\Enums\SmartGroupEvaluationStatus;
use App\Enums\SmartGroupTrigger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SmartGroupEvaluation extends Model
{
    use \Illuminate\Database\Eloquent\Concerns\HasUuids;

    protected $fillable = [
        'group_id',
        'rule_version',
        'trigger',
        'status',
        'started_at',
        'completed_at',
        'matched_count',
    ];

    protected function casts(): array
    {
        return [
            'trigger' => SmartGroupTrigger::class,
            'status' => SmartGroupEvaluationStatus::class,
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(MasteryGroup::class, 'group_id');
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(
            SmartGroupMembership::class,
            'evaluation_id'
        );
    }
}