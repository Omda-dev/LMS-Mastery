<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\RoleEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Admin\ImportAdminUsersRequest;
use App\Http\Requests\Api\Admin\StoreAdminUserRequest;
use App\Http\Requests\Api\Admin\UpdateUserRoleRequest;
use App\Http\Resources\UserResource;
use App\Models\AcademicNode;
use App\Models\AcademicScopeAssignment;
use App\Models\Enrollment;
use App\Models\Group;
use App\Models\StudentProgress;
use App\Models\User;
use App\Services\Notifications\InAppNotificationService;
use App\Services\Security\AuditService;
use App\Services\UserCsvImportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Role;

class UserController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', User::class);

        $users = User::query()
            ->latestFirst()
            ->with(['roles', 'academicScopeAssignments.diplomaNode', 'academicScopeAssignments.group'])
            ->when($request->filled('search'), function ($query) use ($request) {
                $term = mb_strtolower($request->string('search')->trim()->value());
                $search = '%'.$term.'%';
                $query->where(function ($query) use ($search) {
                    $query->whereRaw('lower(name) like ?', [$search])
                        ->orWhereRaw('lower(email) like ?', [$search]);
                });
            })
            ->when($request->filled('role'), function ($query) use ($request) {
                $query->role($request->string('role')->value());
            })
            ->when($request->filled('status'), function ($query) use ($request) {
                $query->where('status', $request->string('status')->value());
            })
            ->paginate(max(1, min((int) $request->integer('per_page', 100), 100)));

        return $this->success([
            'items' => UserResource::collection($users)->resolve(),
            'meta' => [
                'current_page' => $users->currentPage(),
                'last_page' => $users->lastPage(),
                'per_page' => $users->perPage(),
                'total' => $users->total(),
            ],
        ], 'Users retrieved successfully');
    }

    public function store(StoreAdminUserRequest $request, AuditService $audit): JsonResponse
    {
        $this->authorize('create', User::class);
        $validated = $request->validated();

        if (
            $validated['role'] === RoleEnum::SYSTEM_ADMINISTRATOR->value
            && ! $request->user()->hasRole(RoleEnum::SYSTEM_ADMINISTRATOR->value)
        ) {
            return $this->error('Only a System Administrator can create that role.', 403);
        }

        $user = User::query()->create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => $validated['password'],
            'country_code' => $validated['country_code'] ?? null,
            'phone_number' => $validated['phone_number'] ?? null,
            'status' => $validated['status'] ?? 'active',
        ]);

        Role::findOrCreate($validated['role'], 'api');
        $user->syncRoles([$validated['role']]);
        if ($user->hasRole(RoleEnum::STUDENT->value)) {
            $user->ensureStudentProfile();
        }

        app(InAppNotificationService::class)->send($user, 'announcement', 'Your account is ready', 'An administrator created your Mastery account.', 'profile');
        $audit->record($request, 'administrative_action', 'user_created', 'success', $request->user(), [
            'target_user_id' => $user->id,
            'target_email' => $user->email,
            'role' => $validated['role'],
        ]);

        return $this->success(
            UserResource::make($user->load('roles')),
            'User created successfully',
            201
        );
    }

    public function import(ImportAdminUsersRequest $request, UserCsvImportService $importer, AuditService $audit): JsonResponse
    {
        $defaultPassword = trim((string) $request->input('password', ''));
        $result = $importer->import(
            $request->uploadedCsv(),
            $request->user(),
            $defaultPassword !== '' ? $defaultPassword : null,
        );

        $audit->record($request, 'administrative_action', 'users_imported', 'success', $request->user(), [
            'imported_count' => $result['imported_count'],
            'updated_count' => $result['updated_count'] ?? 0,
            'skipped_count' => $result['skipped_count'],
            'failed_count' => $result['failed_count'] ?? 0,
            'duplicate_count' => $result['duplicate_count'] ?? 0,
        ]);

        $changed = ($result['imported_count'] ?? 0) + ($result['updated_count'] ?? 0);
        $message = $changed === 0
            ? 'No users were imported. Check the row details.'
            : $result['imported_count'].' imported, '.($result['updated_count'] ?? 0).' updated.';

        return $this->success($result, $message, $changed > 0 ? 201 : 200);
    }

    public function updateRole(UpdateUserRoleRequest $request, User $user, AuditService $audit): JsonResponse
    {
        if ((int) $request->user()->id === (int) $user->id) {
            return $this->error('You cannot change your own role.', 422);
        }

        if (
            $request->validated('role') === RoleEnum::SYSTEM_ADMINISTRATOR->value
            && ! $request->user()->hasRole(RoleEnum::SYSTEM_ADMINISTRATOR->value)
        ) {
            return $this->error('Only a System Administrator can assign that role.', 403);
        }

        $previousRole = $user->getRoleNames()->first();
        Role::findOrCreate($request->validated('role'), 'api');
        $user->syncRoles([$request->validated('role')]);
        if ($user->hasRole(RoleEnum::STUDENT->value)) {
            $user->ensureStudentProfile();
        }

        app(InAppNotificationService::class)->send($user, 'announcement', 'Your role was updated', 'Your Mastery access role was changed to '.$request->validated('role').'.', 'profile');
        $audit->record($request, 'administrative_action', 'user_role_updated', 'success', $request->user(), [
            'target_user_id' => $user->id,
            'target_email' => $user->email,
            'previous_role' => $previousRole,
            'new_role' => $request->validated('role'),
        ]);

        return $this->success(
            UserResource::make($user->fresh()->load('roles')),
            'User role updated successfully'
        );
    }

    public function updateStatus(Request $request, User $user, AuditService $audit): JsonResponse
    {
        abort_unless($request->user()?->can('users.update'), 403);

        $validated = $request->validate([
            'status' => ['required', Rule::in(['active', 'inactive'])],
        ]);

        if ((int) $request->user()->id === (int) $user->id && $validated['status'] === 'inactive') {
            return $this->error('You cannot deactivate your own account.', 422);
        }

        $previousStatus = $user->status;
        $user->update(['status' => $validated['status']]);

        app(InAppNotificationService::class)->send($user, 'announcement', 'Account status updated', 'Your Mastery account is now '.$validated['status'].'.', 'profile');
        $audit->record($request, 'administrative_action', 'user_status_updated', 'success', $request->user(), [
            'target_user_id' => $user->id,
            'target_email' => $user->email,
            'previous_status' => $previousStatus,
            'new_status' => $validated['status'],
        ]);

        return $this->success(
            UserResource::make($user->fresh()->load('roles')),
            'User status updated successfully'
        );
    }

    public function updateProfile(Request $request, User $user, AuditService $audit): JsonResponse
    {
        abort_unless($request->user()?->can('users.update'), 403);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'location' => ['nullable', 'string', 'max:160'],
            'phone_number' => ['nullable', 'string', 'max:30'],
        ]);

        $user->update($validated);

        app(InAppNotificationService::class)->send($user, 'announcement', 'Profile updated', 'An administrator updated your profile information.', 'profile');
        $audit->record($request, 'administrative_action', 'user_profile_updated', 'success', $request->user(), [
            'target_user_id' => $user->id,
            'target_email' => $user->email,
            'fields_updated' => array_keys($validated),
        ]);

        return $this->success(UserResource::make($user->fresh()->load('roles')), 'User profile updated successfully');
    }

    public function scopeOptions(Request $request): JsonResponse
    {
        $this->authorize('viewAny', User::class);

        return $this->success([
            'diplomas' => AcademicNode::query()
                ->where('level', 'diploma')
                ->orderBy('title')
                ->get(['id', 'title'])
                ->map(fn (AcademicNode $diploma) => ['id' => $diploma->id, 'name' => $diploma->title])
                ->values(),
            'groups' => Group::query()
                ->whereNotNull('academic_node_id')
                ->with('academicNode:id,title')
                ->orderBy('name')
                ->get(['id', 'name', 'academic_node_id', 'status'])
                ->map(fn (Group $group) => [
                    'id' => $group->id,
                    'name' => $group->name,
                    'status' => Group::normalizeLifecycleStatus($group->status),
                    'can_activate' => $group->isActive() || $group->meetsActivationStaffing(),
                    'diploma_node_id' => $group->academic_node_id,
                    'diploma' => $group->academicNode?->title,
                ])
                ->values(),
        ], 'Academic scope options retrieved successfully');
    }

    public function updateAcademicScope(Request $request, User $user, AuditService $audit): JsonResponse
    {
        abort_unless($request->user()?->can('users.update'), 403);
        abort_unless($request->user()->hasAnyRole([
            RoleEnum::ACADEMIC_ADMINISTRATOR->value,
            RoleEnum::SYSTEM_ADMINISTRATOR->value,
        ]), 403);
        abort_unless($user->hasAnyRole([RoleEnum::STUDENT->value, RoleEnum::INSTRUCTOR->value]), 422, 'Academic scope can only be assigned to Students and Instructors.');

        $validated = $request->validate([
            'diploma_node_id' => ['nullable', 'uuid', 'exists:academic_nodes,id'],
            'group_id' => ['nullable', 'uuid', 'exists:groups,id'],
            'group_ids' => ['nullable', 'array'],
            'group_ids.*' => ['uuid', 'distinct', 'exists:groups,id'],
        ]);

        $requestedGroupIds = $validated['group_ids'] ?? (isset($validated['group_id']) ? [$validated['group_id']] : []);
        if (empty($validated['diploma_node_id']) && $requestedGroupIds === []) {
            DB::transaction(function () use ($user): void {
                AcademicScopeAssignment::query()->where('user_id', $user->id)->delete();
                if ($user->hasRole(RoleEnum::STUDENT->value) && $user->student) {
                    Enrollment::query()
                        ->where('student_id', $user->student->id)
                        ->where('status', 'active')
                        ->update(['status' => 'transferred', 'completed_at' => now()]);
                }
            });

            $audit->record($request, 'administrative_action', 'user_academic_scope_cleared', 'success', $request->user(), [
                'target_user_id' => $user->id,
                'target_email' => $user->email,
            ]);

            return $this->success(
                UserResource::make($user->fresh()->load(['roles', 'academicScopeAssignments.diplomaNode', 'academicScopeAssignments.group'])),
                'Academic scope cleared successfully',
            );
        }

        $diploma = AcademicNode::query()
            ->whereKey($validated['diploma_node_id'])
            ->where('level', 'diploma')
            ->firstOrFail();

        $isInstructor = $user->hasRole(RoleEnum::INSTRUCTOR->value);
        abort_unless($isInstructor || count($requestedGroupIds) <= 1, 422, 'A student can be assigned to only one group.');

        $groupIds = $isInstructor
            ? $requestedGroupIds
            : (isset($validated['group_id']) ? [$validated['group_id']] : array_slice($requestedGroupIds, 0, 1));

        abort_unless($groupIds, 422, $isInstructor
            ? 'Select at least one group for this instructor.'
            : 'Select one group for this student.');

        $groups = Group::query()->whereIn('id', $groupIds)->get();
        abort_unless($groups->count() === count($groupIds), 422, 'One or more selected groups do not exist.');
        abort_unless(
            $groups->every(fn (Group $group) => (string) $group->academic_node_id === (string) $diploma->id),
            422,
            'Every selected group must belong to the selected diploma.'
        );

        if ($groups->contains(fn (Group $group) => ! $group->isAssignable())) {
            return $this->error('Only upcoming or active groups can be assigned.', 422);
        }

        DB::transaction(function () use ($user, $diploma, $groups, $isInstructor) {
            if ($isInstructor) {
                AcademicScopeAssignment::query()->where('user_id', $user->id)->delete();
                foreach ($groups as $group) {
                    AcademicScopeAssignment::query()->firstOrCreate([
                        'user_id' => $user->id,
                        'diploma_node_id' => $diploma->id,
                        'group_id' => $group->id,
                    ]);
                }

                return;
            }

            AcademicScopeAssignment::query()->where('user_id', $user->id)->delete();
            $assignment = AcademicScopeAssignment::query()->create([
                'user_id' => $user->id,
                'diploma_node_id' => $diploma->id,
                'group_id' => $groups->first()->id,
            ]);

            if ($user->hasRole(RoleEnum::STUDENT->value)) {
                $student = $user->ensureStudentProfile();
                Enrollment::query()
                    ->where('student_id', $student->id)
                    ->where('group_id', '!=', $assignment->group_id)
                    ->where('status', 'active')
                    ->update(['status' => 'transferred', 'completed_at' => now()]);

                Enrollment::query()->updateOrCreate(
                    ['student_id' => $student->id, 'group_id' => $assignment->group_id],
                    ['status' => 'active', 'enrolled_at' => now(), 'completed_at' => null],
                );

                $targetGroup = $groups->first();
                $targetGroupId = (string) $targetGroup->id;
                $targetGroupName = $targetGroup->name ?? $targetGroupId;
                $diplomaSlug = Str::slug($diploma->title, '_');

                $syncProgress = function (string $stId, string $grpId) use ($diplomaSlug) {
                    $stId = trim($stId);
                    $grpId = trim($grpId);
                    if ($stId === '' || $grpId === '') {
                        return;
                    }
                    try {
                        StudentProgress::query()->updateOrCreate(
                            ['student_id' => $stId, 'group_id' => $grpId],
                            [
                                'diploma_id' => $diplomaSlug,
                                'current_module' => 1,
                                'current_session' => 1,
                                'status' => 'enrolled',
                            ]
                        );
                    } catch (\Illuminate\Database\QueryException $e) {
                        if ($e->getCode() === '23505' || str_contains($e->getMessage(), '23505') || str_contains($e->getMessage(), 'unique constraint')) {
                            StudentProgress::query()
                                ->where('student_id', $stId)
                                ->where('group_id', $grpId)
                                ->update([
                                    'diploma_id' => $diplomaSlug,
                                    'status' => 'enrolled',
                                ]);
                        } else {
                            throw $e;
                        }
                    }
                };

                $syncProgress((string) $student->id, $targetGroupId);
                if ($targetGroupName !== $targetGroupId) {
                    $syncProgress((string) $student->id, $targetGroupName);
                }

                if ($student->external_id) {
                    $extId = trim((string) $student->external_id);
                    if ($extId !== '' && strtolower($extId) !== strtolower(trim((string) $student->id))) {
                        $syncProgress($extId, $targetGroupId);
                        if ($targetGroupName !== $targetGroupId) {
                            $syncProgress($extId, $targetGroupName);
                        }
                    }
                }
            }
        });
        $groups->each(fn (Group $group) => $group->fresh()?->syncActivationFromStaffing());
        app(InAppNotificationService::class)->send($user, 'announcement', 'Academic scope updated', 'Your assigned diploma and group scope was updated.', $isInstructor ? 'instructor-scope' : 'my-learning');
        $audit->record($request, 'administrative_action', 'user_academic_scope_updated', 'success', $request->user(), [
            'target_user_id' => $user->id,
            'target_email' => $user->email,
            'diploma_node_id' => $diploma->id,
            'group_ids' => $groups->pluck('id')->values()->all(),
        ]);
        return $this->success(
            UserResource::make($user->fresh()->load(['roles', 'academicScopeAssignments.diplomaNode', 'academicScopeAssignments.group'])),
            'Academic scope updated successfully',
        );
    }

    public function destroy(Request $request, User $user, AuditService $audit): JsonResponse
    {
        $this->authorize('delete', $user);
        abort_unless($request->user()->hasRole(RoleEnum::SYSTEM_ADMINISTRATOR->value), 403);

        if ((int) $request->user()->id === (int) $user->id) {
            return $this->error('You cannot delete your own account.', 422);
        }

        $audit->record($request, 'administrative_action', 'user_deleted', 'success', $request->user(), [
            'target_user_id' => $user->id,
            'target_email' => $user->email,
            'role' => $user->getRoleNames()->first(),
        ]);
        $user->delete();

        return $this->success(['id' => $user->id], 'User deleted successfully');
    }
}
