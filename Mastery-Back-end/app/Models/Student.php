<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Student extends Model
{
    use HasUuids;

    protected $fillable = [
        'user_id',
        'external_id',
        'full_name',
        'status',
        'available_study_days',
        'available_minutes_per_day',
        'withdrawn_at',
        'last_synced_at',
    ];

    protected function casts(): array
    {
        return [
            'available_study_days' => 'array',
            'available_minutes_per_day' => 'integer',
            'withdrawn_at' => 'datetime',
            'last_synced_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(Attempt::class);
    }

    public function masteryScores(): HasMany
    {
        return $this->hasMany(MasteryScore::class);
    }

    public function enrolments(): HasMany
    {
        return $this->hasMany(Enrolment::class);
    }

    public function groupEnrollments(): HasMany
    {
        return $this->hasMany(Enrollment::class);
    }

    public function enrollments(): HasMany
    {
        return $this->hasMany(Enrollment::class);
    }


    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(
            Group::class,
            'enrollments'
        )->withPivot([
            'id',
            'status',
            'enrolled_at',
            'completed_at',
        ])->withTimestamps();
    }

    public function revisionPlans(): HasMany
    {
        return $this->hasMany(RevisionPlan::class);
    }

    public function smartGroupMemberships(): HasMany
    {
        return $this->hasMany(SmartGroupMembership::class);
    }

    public function dailyPlans(): HasMany
    {
        return $this->hasMany(DailyPlan::class);
    }

    /**
     * @return array{group_id: string|null, diploma_id: string|null, group_name: string|null, diploma_name: string|null}
     */
    public function chatPlacement(): array
    {
        $this->loadMissing([
            'user.academicScopeAssignments.diplomaNode',
            'user.academicScopeAssignments.group',
            'groupEnrollments.group.academicNode',
        ]);

        $scope = $this->user?->academicScopeAssignments
            ->first(fn (AcademicScopeAssignment $assignment) => $assignment->diploma_node_id || $assignment->group_id);

        $enrollment = $this->groupEnrollments
            ->filter(fn (Enrollment $row) => ($row->status ?? 'active') === 'active')
            ->sortByDesc(fn (Enrollment $row) => $row->enrolled_at?->timestamp ?? 0)
            ->first();

        $group = $scope?->group ?? $enrollment?->group;
        $diploma = $scope?->diplomaNode ?? $group?->academicNode;

        return [
            'group_id' => $scope?->group_id ?? $enrollment?->group_id ?? $group?->id,
            'diploma_id' => $scope?->diploma_node_id ?? $group?->academic_node_id ?? $diploma?->id,
            'group_name' => $group?->name,
            'diploma_name' => $diploma?->title,
        ];
    }

    public function hasChatPlacement(): bool
    {
        $placement = $this->chatPlacement();

        return filled($placement['diploma_id']) && filled($placement['group_id']);
    }

    public function accessibleAcademicNodeIds(): array
    {
        $ids = collect();

        $directIds = $this->groups()
            ->whereNotNull('groups.academic_node_id')
            ->pluck('groups.academic_node_id');

        $assignedDiplomaId = $this->user?->academicScopeAssignment?->diploma_node_id;
        if ($assignedDiplomaId) {
            $directIds->push($assignedDiplomaId);
        }

        $this->enrolments()
            ->with('crmGroup.course')
            ->get()
            ->each(function (Enrolment $enrolment) use ($directIds): void {
                $nodeId = $enrolment->crmGroup?->course?->academic_node_id;
                if ($nodeId) {
                    $directIds->push($nodeId);
                }
            });

        $directIds = $directIds->filter()->unique()->values();
        if ($directIds->isNotEmpty()) {
            $matchedById = AcademicNode::query()
                ->with(['parent.parent', 'children.children'])
                ->whereIn('id', $directIds)
                ->get();
            foreach ($matchedById as $node) {
                $ids = $ids->merge($this->academicNodeFamilyIds($node));
            }
        }

        $titles = $this->groups()->pluck('groups.name');

        $this->enrolments()
            ->with(['crmGroup.course.diploma'])
            ->get()
            ->each(function (Enrolment $enrolment) use ($titles): void {
                $titles->push($enrolment->crmGroup?->name);
                $titles->push($enrolment->crmGroup?->course?->name);
                $enrolment->crmGroup?->course?->diploma
                    ? $titles->push($enrolment->crmGroup->course->diploma->name)
                    : null;
            });

        $titles = $titles->filter()->unique()->values();
        if ($titles->isNotEmpty()) {
            $matched = AcademicNode::query()
                ->with(['parent.parent', 'children.children'])
                ->whereIn('title', $titles)
                ->get();
            foreach ($matched as $node) {
                $ids = $ids->merge($this->academicNodeFamilyIds($node));
            }
        }

        return $ids->unique()->values()->all();
    }

    public function canAccessAssignment(Assignment $assignment): bool
    {
        if ($assignment->status !== 'published') {
            return false;
        }

        $groupIds = $this->groups()->pluck('groups.id');
        $nodeIds = $this->accessibleAcademicNodeIds();

        $targeted = $assignment->targets()
            ->where(function ($query) use ($groupIds): void {
                $query
                    ->where(function ($query): void {
                        $query->where('target_type', 'student')
                            ->where('target_id', $this->id);
                    })
                    ->orWhere(function ($query) use ($groupIds): void {
                        $query->where('target_type', 'group')
                            ->whereIn('target_id', $groupIds);
                    });
            })
            ->exists();

        if ($targeted) {
            return true;
        }

        if ($nodeIds === []) {
            return false;
        }

        return $assignment->placements()
            ->where('status', 'published')
            ->whereIn('academic_node_id', $nodeIds)
            ->exists();
    }

    /**
     * @return list<string>
     */
    private function academicNodeFamilyIds(AcademicNode $node): array
    {
        $ids = [$node->id];

        $parent = $node->parent;
        while ($parent) {
            $ids[] = $parent->id;
            $parent = $parent->parent;
        }

        $walk = function (AcademicNode $current) use (&$walk, &$ids): void {
            foreach ($current->children as $child) {
                $ids[] = $child->id;
                $walk($child);
            }
        };
        $walk($node);

        return $ids;
    }

    public function masteryGroups(): BelongsToMany
    {
        return $this->belongsToMany(
            MasteryGroup::class,
            'mastery_group_members',
            'student_id',
            'group_id'
        )->withPivot(['id', 'added_by'])->withTimestamps();
    }

    public function masteryEvidences(): HasMany
    {
        return $this->hasMany(
            MasteryEvidence::class
        );
    }

    public function sessionProgresses(): HasMany
    {
        return $this->hasMany(StudentSessionProgress::class);
    }
}
