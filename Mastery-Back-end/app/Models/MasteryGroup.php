<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MasteryGroup extends Model
{
    use HasUuids;

    protected $fillable = [
        'name',
        'type',
        'purpose',
        'created_by',
        'delivery_scope_id',
        'status',
        'source',
        'focus_topic_id',
        'target_session_ids',
        'approval_note',
        'reviewed_by',
        'reviewed_at',
    ];

    protected function casts(): array
    {
        return [
            'type' => \App\Enums\GroupType::class,
            'status' => \App\Enums\GroupStatus::class,
            'reviewed_at' => 'datetime',
            'target_session_ids' => 'array',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function deliveryScope(): BelongsTo
    {
        return $this->belongsTo(InstructorScope::class, 'delivery_scope_id');
    }

    public function focusTopic(): BelongsTo
    {
        return $this->belongsTo(Topic::class, 'focus_topic_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function smartGroupRules(): HasMany
    {
        return $this->hasMany(SmartGroupRule::class, 'group_id');
    }

    public function smartGroupEvaluations(): HasMany
    {
        return $this->hasMany(SmartGroupEvaluation::class, 'group_id');
    }

    public function smartGroupMemberships(): HasMany
    {
        return $this->hasMany(SmartGroupMembership::class, 'group_id');
    }

    public function practiceExams(): HasMany
    {
        return $this->hasMany(SmartGroupPracticeExam::class, 'group_id');
    }

    public function smartGroupPracticeExams(): HasMany
    {
        return $this->hasMany(SmartGroupPracticeExam::class, 'group_id');
    }

    public function scopeActive($query)
    {
        return $query->where('status', \App\Enums\GroupStatus::ACTIVE->value);
    }
}
