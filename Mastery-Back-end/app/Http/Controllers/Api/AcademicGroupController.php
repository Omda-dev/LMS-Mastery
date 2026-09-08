<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Academic\StoreAcademicGroupRequest;
use App\Http\Requests\Api\Academic\UpdateAcademicGroupRequest;
use App\Http\Resources\GroupResource;
use App\Models\AcademicNode;
use App\Models\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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
            'status' => $validated['status'] ?? 'active',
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
        $group->update(['name' => $request->validated('name')]);

        return $this->success(
            GroupResource::make($group->fresh()->load('academicNode:id,title,status,level')),
            'Group updated successfully'
        );
    }
}
