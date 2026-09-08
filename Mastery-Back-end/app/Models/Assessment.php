<?php

namespace App\Models;

use App\Enums\AssessmentStatus;
use App\Enums\AssessmentType;
use App\Enums\ReleaseMode;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Assessment extends Model
{
    use HasUuids;

    protected $fillable = [
        'created_by',
        'blueprint_id',
        'title',
        'type',
        'status',
        'is_graded',
        'release_mode',
        'scheduled_release_at',
        'max_attempts',
        'result_selection',
        'due_at',
        'personalization_enabled',
        'form_count',
        'randomize_item_order',
        'randomize_option_order',
        'duration_minutes',
        'attempt_limit',
        'result_selection_rule',
        'result_release_mode',
        'reviewed_by',
        'reviewed_at',
        'rejection_reason',
    ];

    protected function casts(): array
    {
        return [
            'type' => AssessmentType::class,
            'status' => AssessmentStatus::class,
            'release_mode' => ReleaseMode::class,
            'is_graded' => 'boolean',
            'personalization_enabled' => 'boolean',
            'randomize_item_order' => 'boolean',
            'randomize_option_order' => 'boolean',
            'scheduled_release_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'due_at' => 'datetime',
        ];
    }

    public function isGraded(): bool
    {
        if ($this->type instanceof AssessmentType) {
            return $this->type->isGraded();
        }

        return (bool) $this->is_graded;
    }

    public function specification(): BelongsTo
    {
        return $this->belongsTo(Blueprint::class, 'blueprint_id');
    }

    public function blueprint(): HasOne
    {
        return $this->hasOne(AssessmentBlueprint::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function audiences(): HasMany
    {
        return $this->hasMany(AssessmentAudience::class);
    }

    public function forms(): HasMany
    {
        return $this->hasMany(AssessmentForm::class);
    }

    public function assemblyRuns(): HasMany
    {
        return $this->hasMany(AssemblyRun::class);
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(Attempt::class);
    }

    public function resultRelease(): HasOne
    {
        return $this->hasOne(AssessmentResultRelease::class, 'assessment_id');
    }

    public function deliveryScopes(): HasMany
    {
        return $this->hasMany(AssessmentDeliveryScope::class);
    }

    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(Group::class, 'assessment_group');
    }
}
