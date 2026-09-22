<?php

namespace App\Models;

use App\Enums\RoleEnum;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Group extends Model
{
    use HasUuids;

    protected $fillable = [
        'name',
        'external_id',
        'academic_node_id',
        'start_date',
        'end_date',
        'status',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
    ];

    public const STATUS_UPCOMING = 'upcoming';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_END = 'end';

    public const MIN_STUDENTS_TO_ACTIVATE = 2;

    public const MIN_INSTRUCTORS_TO_ACTIVATE = 1;

    public static function normalizeLifecycleStatus(?string $status): string
    {
        return match (strtolower(trim((string) $status))) {
            'end', 'completed', 'cancelled' => self::STATUS_END,
            'upcoming', 'start', 'planned' => self::STATUS_UPCOMING,
            default => self::STATUS_ACTIVE,
        };
    }

    public function isEnded(): bool
    {
        return self::normalizeLifecycleStatus($this->status) === self::STATUS_END;
    }

    public function isUpcoming(): bool
    {
        return self::normalizeLifecycleStatus($this->status) === self::STATUS_UPCOMING;
    }

    public function isAssignable(): bool
    {
        return ! $this->isEnded();
    }

    public function instructorAssignmentCount(): int
    {
        return AcademicScopeAssignment::query()
            ->where('group_id', $this->id)
            ->whereHas('user', fn ($query) => $query->role(RoleEnum::INSTRUCTOR->value))
            ->count();
    }

    public function activeStudentCount(): int
    {
        return $this->enrollments()->where('status', 'active')->count();
    }

    public function syncActivationFromStaffing(): void
    {
        if ($this->isEnded() || ! $this->isUpcoming()) {
            return;
        }

        if ($this->instructorAssignmentCount() < self::MIN_INSTRUCTORS_TO_ACTIVATE) {
            return;
        }

        if ($this->activeStudentCount() < self::MIN_STUDENTS_TO_ACTIVATE) {
            return;
        }

        $this->update(['status' => self::STATUS_ACTIVE]);
    }

    public function academicNode(): BelongsTo
    {
        return $this->belongsTo(AcademicNode::class, 'academic_node_id');
    }

    public function diploma(): BelongsTo
    {
        return $this->academicNode();
    }

    public function enrollments(): HasMany
    {
        return $this->hasMany(Enrollment::class);
    }

    public function students(): BelongsToMany
    {
        return $this->belongsToMany(
            Student::class,
            'enrollments'
        )->withPivot([
            'id',
            'status',
            'enrolled_at',
            'completed_at',
        ])->withTimestamps();
    }

    public function assessments(): BelongsToMany
    {
        return $this->belongsToMany(
            Assessment::class,
            'assessment_group'
        );
    }

    public function groupSessions(): HasMany
    {
        return $this->hasMany(GroupSession::class);
    }

    public function studentSessionProgresses(): HasMany
    {
        return $this->hasMany(StudentSessionProgress::class);
    }
}
