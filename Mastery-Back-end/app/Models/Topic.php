<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Topic extends Model
{
    use HasUuids;

    public const KIND_GROUP = 'group';

    public const KIND_TOPIC = 'topic';

    public const STATUS_UPCOMING = 'upcoming';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_RETIRED = 'retired';

    protected $fillable = [
        'crm_external_id',
        'parent_topic_id',
        'diploma_node_id',
        'academic_group_id',
        'course_node_id',
        'session_node_id',
        'name',
        'code',
        'description',
        'kind',
        'status',
        'display_order',
        'is_active',
        'retired_at',
        'retired_by',
        'last_synced_at',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'last_synced_at' => 'datetime',
            'retired_at' => 'datetime',
            'display_order' => 'integer',
        ];
    }

    public function masteryEvidences(): HasMany
    {
        return $this->hasMany(MasteryEvidence::class);
    }

    public function masteryScores(): HasMany
    {
        return $this->hasMany(MasteryScore::class);
    }

    public function questions(): HasMany
    {
        return $this->hasMany(Question::class);
    }

    public function planItems(): HasMany
    {
        return $this->hasMany(PlanItem::class);
    }

    public function parentTopic(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_topic_id');
    }

    public function parent(): BelongsTo
    {
        return $this->parentTopic();
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_topic_id');
    }

    public function diploma(): BelongsTo
    {
        return $this->belongsTo(AcademicNode::class, 'diploma_node_id');
    }

    public function academicGroup(): BelongsTo
    {
        return $this->belongsTo(Group::class, 'academic_group_id');
    }

    public function courseNode(): BelongsTo
    {
        return $this->belongsTo(AcademicNode::class, 'course_node_id');
    }

    public function sessionNode(): BelongsTo
    {
        return $this->belongsTo(AcademicNode::class, 'session_node_id');
    }

    public function sessionTopics(): HasMany
    {
        return $this->hasMany(SessionTopic::class);
    }

    public function blueprintTopicRules(): HasMany
    {
        return $this->hasMany(BlueprintTopicRule::class);
    }

    public function assessmentBlueprintRows(): HasMany
    {
        return $this->hasMany(AssessmentBlueprintRow::class, 'topic_id');
    }

    public function focusedSmartGroups(): HasMany
    {
        return $this->hasMany(MasteryGroup::class, 'focus_topic_id');
    }

    public function learningMaterials(): HasMany
    {
        return $this->hasMany(LearningMaterial::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where(function (Builder $inner) {
            $inner->where('status', self::STATUS_ACTIVE)
                ->orWhere(function (Builder $legacy) {
                    $legacy->whereNull('status')->where('is_active', true);
                });
        });
    }

    public function scopeUpcoming(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_UPCOMING);
    }

    public function scopeRetired(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_RETIRED);
    }

    public function scopeOperational(Builder $query): Builder
    {
        return $query->leafTopics()
            ->active()
            // A topic that sits under a group is operational only while that
            // group is — that is what keeps upcoming curriculum out of the
            // pickers. A topic with no group at all was never gated by one:
            // AcademicModuleController creates a topic straight from an
            // academic module and sets no parent, so demanding one hid every
            // module-backed topic from /api/topics. That silently emptied the
            // Smart Group focus-topic list and the Question Bank picker of the
            // exact topics an exam had just been built on.
            ->where(function (Builder $inner) {
                $inner->whereNull('parent_topic_id')
                    ->orWhereHas('parentTopic', function (Builder $parent) {
                        $parent->where('kind', self::KIND_GROUP)
                            ->where('status', self::STATUS_ACTIVE);
                    });
            });
    }

    public function scopeLeafTopics(Builder $query): Builder
    {
        return $query->where('kind', self::KIND_TOPIC);
    }

    public function scopeGroups(Builder $query): Builder
    {
        return $query->where('kind', self::KIND_GROUP);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('display_order')->orderBy('name');
    }
}
