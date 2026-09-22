<?php

namespace App\Models;

use App\Enums\AssessmentStatus;
use App\Enums\AssessmentType;
use App\Enums\ReleaseMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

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
        'available_from',
        'last_allowed_start',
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
            'randomize_item_order' => 'boolean',
            'randomize_option_order' => 'boolean',
            'scheduled_release_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'due_at' => 'datetime',
            'available_from' => 'datetime',
            'last_allowed_start' => 'datetime',
        ];
    }

    public function isGraded(): bool
    {
        if ($this->type instanceof AssessmentType) {
            return $this->type->isGraded();
        }

        return (bool) $this->is_graded;
    }

    /**
     * Phase O-1: pure temporal availability-window checks — deliberately
     * separate from publish status, Assigned Groups (G-1) eligibility, and
     * attempt-limit eligibility, which are enforced independently elsewhere
     * (AssessmentManagementController::publish(), Assessment::isVisibleToStudent(),
     * AttemptLifecycleService::startOrResume()). Both boundaries are inclusive:
     * `now == available_from` and `now == last_allowed_start` are both allowed —
     * only strictly before/after the window blocks.
     */
    public function isBeforeAvailabilityWindow(?Carbon $at = null): bool
    {
        $at ??= now();

        return $this->available_from !== null && $at->lt($this->available_from);
    }

    public function isPastLastAllowedStart(?Carbon $at = null): bool
    {
        $at ??= now();

        return $this->last_allowed_start !== null && $at->gt($this->last_allowed_start);
    }

    /**
     * Whether a brand-new attempt may start at $at, purely on the temporal
     * window. Does not consider publish status, group eligibility, or
     * attempt limits — callers combine this with those independently.
     */
    public function canStartNewAttemptAt(?Carbon $at = null): bool
    {
        return ! $this->isBeforeAvailabilityWindow($at) && ! $this->isPastLastAllowedStart($at);
    }

    /** @return 'upcoming'|'available'|'closed' */
    public function availabilityStatus(?Carbon $at = null): string
    {
        if ($this->isBeforeAvailabilityWindow($at)) {
            return 'upcoming';
        }

        if ($this->isPastLastAllowedStart($at)) {
            return 'closed';
        }

        return 'available';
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

    /** Group -> Form assignments for this assessment (see assessment_group_forms). */
    public function groupForms(): HasMany
    {
        return $this->hasMany(AssessmentGroupForm::class);
    }

    /**
     * G-1 (Assigned Groups access control): an assessment with zero assigned
     * groups stays visible to every eligible student (backward-compatible
     * default — unchanged). An assessment with one or more assigned groups
     * is visible only to a student with an ACTIVE enrollment in at least one
     * of those groups. Enforced as a single database query (EXISTS/NOT
     * EXISTS subqueries) — never by loading rows and filtering in PHP.
     *
     * Membership is the project's existing canonical architecture:
     * Student -[enrollments (status)]-> Group, i.e. Group::students()/
     * Student::groups() via the `enrollments` pivot, the same relation
     * Student\GroupController already uses (`wherePivot('status', 'active')`).
     */
    public function scopeVisibleToStudent(Builder $query, Student $student): Builder
    {
        return $query->where(function (Builder $scope) use ($student) {
            // An assessment that names an audience is readable only by that
            // audience. Group assignment alone could not express this: a
            // practice paper built for one student's daily plan belongs to no
            // group, and "no group" means "everyone" in the branch below, so
            // without this every student would be handed every other student's
            // remediation. Audiences are checked first and are exclusive — an
            // assessment that names one is never widened by the group rules.
            $scope->whereHas('audiences', function (Builder $audience) use ($student) {
                $audience->where('student_id', $student->id)
                    ->orWhereHas('masteryGroup.smartGroupMemberships', function (Builder $membership) use ($student) {
                        $membership->where('student_id', $student->id);
                    });
            })->orWhere(function (Builder $unscoped) use ($student) {
                $unscoped->doesntHave('audiences')
                    ->where(function (Builder $byGroup) use ($student) {
                        $byGroup->doesntHave('groups')
                            ->orWhereHas('groups', function (Builder $groupQuery) use ($student) {
                                $groupQuery->whereHas('students', function (Builder $studentQuery) use ($student) {
                                    $studentQuery->where('students.id', $student->id)
                                        ->where('enrollments.status', 'active');
                                });
                            });
                    });
            });
        });
    }

    /**
     * Single-model convenience wrapper around scopeVisibleToStudent(), used
     * where an Assessment instance is already resolved (route-model binding)
     * and only an eligibility check — not a list query — is needed.
     */
    public function isVisibleToStudent(Student $student): bool
    {
        return static::query()->whereKey($this->getKey())->visibleToStudent($student)->exists();
    }
}
