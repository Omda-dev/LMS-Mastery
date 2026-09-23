<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Academic\StoreAcademicGroupRequest;
use App\Http\Requests\Api\Academic\UpdateAcademicGroupRequest;
use App\Http\Resources\GroupResource;
use App\Models\AcademicNode;
use App\Models\AcademicScopeAssignment;
use App\Models\Enrollment;
use App\Models\Group;
use App\Models\LearningMaterial;
use App\Models\StudentProgress;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class AcademicGroupController extends Controller
{
    public function diplomas(): JsonResponse
    {
        Gate::authorize('viewAny', Group::class);

        $diplomas = AcademicNode::query()
            ->where('level', 'diploma')
            ->orderBy('title')
            ->get(['id', 'title', 'status'])
            ->map(fn (AcademicNode $diploma) => [
                'id' => $diploma->id,
                'name' => $diploma->title,
                'title' => $diploma->title,
                'status' => $diploma->status,
            ]);

        return $this->success(
            ['items' => $diplomas],
            'Diplomas retrieved successfully'
        );
    }

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Group::class);

        $diplomaId = $request->query('diploma_id') ?? $request->query('diploma_node_id');

        $groups = Group::query()
            ->with('academicNode:id,title,status,level')
            ->when($diplomaId, fn ($query) => $query->where('academic_node_id', $diplomaId))
            ->whereNotNull('academic_node_id')
            ->orderBy('name')
            ->get();

        return $this->success(
            GroupResource::collection($groups),
            'Groups retrieved successfully'
        );
    }

    public function store(StoreAcademicGroupRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $names = collect($validated['names'] ?? [$validated['name'] ?? null])
            ->filter(fn ($name) => is_string($name) && trim($name) !== '')
            ->map(fn ($name) => trim($name))
            ->values();

        $groups = $names->map(fn (string $name) => Group::query()->create([
            'name' => $name,
            'academic_node_id' => $validated['diploma_id'],
            'status' => Group::STATUS_UPCOMING,
            'start_date' => $validated['start_date'] ?? null,
            'end_date' => $validated['end_date'] ?? null,
        ])->load('academicNode:id,title,status,level'));

        if ($groups->count() === 1) {
            return $this->success(
                GroupResource::make($groups->first()),
                'Group created successfully',
                201
            );
        }

        return $this->success(
            GroupResource::collection($groups),
            'Groups created successfully',
            201
        );
    }

    public function update(UpdateAcademicGroupRequest $request, Group $group): JsonResponse
    {
        $validated = $request->validated();
        $payload = [];
        if (array_key_exists('name', $validated) && is_string($validated['name']) && trim($validated['name']) !== '') {
            $payload['name'] = trim($validated['name']);
        }
        if (array_key_exists('status', $validated) && is_string($validated['status'])) {
            $payload['status'] = Group::normalizeLifecycleStatus($validated['status']);
        }
        if (array_key_exists('status', $payload)) {
            $nextStatus = $payload['status'];
            if ($group->isEnded() && $nextStatus !== Group::STATUS_END) {
                return $this->error(Group::ENDED_STATUS_MESSAGE, 422);
            }
            if (($group->isActive() || $group->meetsActivationStaffing()) && $nextStatus !== Group::STATUS_END) {
                return $this->error(Group::LOCKED_STATUS_MESSAGE, 422);
            }
            if ($nextStatus === Group::STATUS_ACTIVE && ! $group->meetsActivationStaffing()) {
                return $this->error(Group::ACTIVATION_REQUIREMENT_MESSAGE, 422);
            }
        }
        if ($payload) {
            $group->update($payload);
        }

        if (($payload['status'] ?? null) === Group::STATUS_END) {
            AcademicScopeAssignment::query()->where('group_id', $group->id)->delete();
            Enrollment::query()
                ->where('group_id', $group->id)
                ->where('status', 'active')
                ->update(['status' => 'transferred', 'completed_at' => now()]);
        }

        return $this->success(
            GroupResource::make($group->fresh()->load('academicNode:id,title,status,level')),
            'Group updated successfully'
        );
    }

    public function destroy(Request $request, Group $group): JsonResponse
    {
        Gate::authorize('delete', $group);

        $id = $group->id;
        $name = $group->name;

        DB::transaction(function () use ($group) {
            $group->assessments()->detach();
            $group->enrollments()->delete();
            $group->groupSessions()->delete();
            $group->studentSessionProgresses()->delete();
            AcademicScopeAssignment::query()->where('group_id', $group->id)->delete();
            LearningMaterial::query()->where('group_id', $group->id)->update(['group_id' => null]);
            StudentProgress::query()->where(function ($query) use ($group) {
                $query->where('group_id', $group->id)->orWhere('group_id', $group->name);
            })->delete();
            $group->delete();
        });

        return $this->success(['id' => $id, 'name' => $name, 'deleted' => true], 'Group deleted successfully');
    }
}
