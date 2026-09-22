<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\RoleEnum;
use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\CrmGroup;
use App\Models\InstructorScope;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Which courses an instructor is responsible for.
 *
 * Nothing in the application wrote this table: rows came from a demo seeder,
 * and in production they are expected from a CRM sync that Sprint 3 runs
 * without. An instructor with no row here is refused everywhere scope is
 * checked — they cannot edit their own sessions, their Smart Group previews
 * match nobody, and their weakness map is empty — so until CRM is connected
 * somebody has to be able to record it.
 */
class InstructorScopeController extends Controller
{
    /**
     * Everything the assignment screen needs: the current rows and the lists
     * to choose from.
     */
    public function index(): JsonResponse
    {
        $scopes = InstructorScope::query()
            ->with(['instructor:id,name,email', 'course:id,name', 'crmGroup:id,name'])
            ->get()
            ->map(fn (InstructorScope $scope) => [
                'id' => $scope->id,
                'instructor' => [
                    'id' => $scope->instructor?->id,
                    'name' => $scope->instructor?->name,
                    'email' => $scope->instructor?->email,
                ],
                'course' => $scope->course ? ['id' => $scope->course->id, 'name' => $scope->course->name] : null,
                'crm_group' => $scope->crmGroup ? ['id' => $scope->crmGroup->id, 'name' => $scope->crmGroup->name] : null,
            ]);

        return $this->success([
            'items' => $scopes,
            'instructors' => User::query()
                ->whereHas('roles', fn ($query) => $query->where('name', RoleEnum::INSTRUCTOR->value))
                ->orderBy('name')
                ->get(['id', 'name', 'email']),
            'courses' => Course::query()->orderBy('name')->get(['id', 'name']),
            'crm_groups' => CrmGroup::query()->orderBy('name')->get(['id', 'name']),
        ], 'Instructor scopes retrieved successfully');
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'instructor_id' => ['required', 'integer', 'exists:users,id'],
            'course_id' => ['nullable', 'uuid', 'exists:courses,id'],
            'crm_group_id' => ['nullable', 'uuid', 'exists:crm_groups,id'],
        ]);

        // A scope naming neither is a row that grants nothing and blocks the
        // unique key for the pair that would.
        if (blank($validated['course_id'] ?? null) && blank($validated['crm_group_id'] ?? null)) {
            return $this->error('Name a course, a group, or both.', 422);
        }

        $instructor = User::findOrFail($validated['instructor_id']);
        if (! $instructor->hasRole(RoleEnum::INSTRUCTOR->value)) {
            return $this->error('That user is not an instructor.', 422);
        }

        $scope = InstructorScope::query()->firstOrCreate([
            'instructor_id' => $validated['instructor_id'],
            'course_id' => $validated['course_id'] ?? null,
            'crm_group_id' => $validated['crm_group_id'] ?? null,
        ]);

        return $this->success(
            ['id' => $scope->id],
            $scope->wasRecentlyCreated ? 'Instructor scope assigned' : 'That scope already exists',
            $scope->wasRecentlyCreated ? 201 : 200,
        );
    }

    public function destroy(InstructorScope $instructorScope): JsonResponse
    {
        $instructorScope->delete();

        return $this->success(null, 'Instructor scope removed');
    }
}
