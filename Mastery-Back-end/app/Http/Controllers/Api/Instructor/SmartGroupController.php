<?php

namespace App\Http\Controllers\Api\Instructor;

use App\Actions\Groups\CreateSmartGroup;
use App\Actions\Groups\EvaluateSmartGroup;
use App\Actions\Groups\MutateSmartGroupMembers;
use App\Actions\Groups\PreviewSmartGroup;
use App\Enums\GroupStatus;
use App\Enums\GroupType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Instructor\MutateSmartGroupMembersRequest;
use App\Http\Requests\Api\Instructor\PreviewSmartGroupRequest;
use App\Http\Requests\Api\Instructor\StoreSmartGroupRequest;
use App\Http\Requests\Api\Instructor\UpdateSmartGroupRequest;
use App\Http\Resources\SmartGroupResource;
use App\Models\MasteryGroup;
use App\Models\Student;
use App\Support\InstructorScopeGuard;
use App\Enums\RoleEnum;
use App\Services\Notifications\InAppNotificationService;
use App\Services\SmartGroupRuleEvaluator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class SmartGroupController extends Controller
{
    public function index(Request $request, InstructorScopeGuard $scopeGuard): JsonResponse
    {
        $this->authorize('preview', MasteryGroup::class);

        $groups = MasteryGroup::query()
            ->where('type', GroupType::SMART->value)
            ->when(
                ! $scopeGuard->isPrivilegedAdmin($request->user()),
                fn ($query) => $query->where('created_by', $request->user()->id),
            )
            ->with(['smartGroupRules', 'smartGroupMemberships.student', 'focusTopic', 'creator'])
            ->withCount('smartGroupMemberships')
            ->latest()
            ->paginate(max(1, min((int) $request->integer('per_page', 15), 100)));

        return $this->success([
            'items' => SmartGroupResource::collection($groups)->resolve(),
            'meta' => [
                'current_page' => $groups->currentPage(),
                'last_page' => $groups->lastPage(),
                'per_page' => $groups->perPage(),
                'total' => $groups->total(),
            ],
        ], 'Smart groups retrieved successfully');
    }

    public function store(
        StoreSmartGroupRequest $request,
        CreateSmartGroup $action,
        MutateSmartGroupMembers $members,
        InstructorScopeGuard $scopeGuard,
        SmartGroupRuleEvaluator $evaluator,
    ): JsonResponse {
        $this->authorize('create', MasteryGroup::class);

        $conditions = $request->validated('conditions');
        $topLevelTopicId = $request->validated('topic_id');
        if ($conditions && $topLevelTopicId) {
            foreach ($conditions as &$condition) {
                if (empty($condition['topic_id'])) {
                    $condition['topic_id'] = $topLevelTopicId;
                }
            }
            unset($condition);
        }

        $ruleDefinition = $conditions
            ? ['operator' => $request->validated('operator'), 'conditions' => $conditions]
            : null;
        $studentIds = $request->validated('students', []);

        $matchedStudentIds = collect();
        if ($ruleDefinition !== null) {
            $scopeStudentIds = $scopeGuard->isPrivilegedAdmin($request->user())
                ? null
                : $scopeGuard->studentIdsInScope($request->user());

            $matchedStudentIds = $evaluator->evaluateDefinition($ruleDefinition, $scopeStudentIds);

            if ($matchedStudentIds->count() < 2) {
                return $this->error('Automatic smart group requires at least 2 matching students.', 422);
            }
        }

        try {
            $group = DB::transaction(function () use ($request, $action, $members, $ruleDefinition, $studentIds, $matchedStudentIds) {
                $group = $action->handle(
                    [
                        'name' => $request->validated('name'),
                        'purpose' => $request->validated('purpose'),
                        'source' => 'instructor',
                        'created_by' => $request->user()->id,
                        'focus_topic_id' => $request->validated('topic_id'),
                    ],
                    $ruleDefinition,
                );

                if ($ruleDefinition !== null) {
                    foreach ($matchedStudentIds as $matchedId) {
                        $group->smartGroupMemberships()->create([
                            'student_id' => $matchedId,
                            'source' => 'ai',
                            'evaluation_id' => null,
                            'matched_at' => now(),
                        ]);
                    }
                } else {
                    foreach ($studentIds as $studentId) {
                        $members->add($group, Student::query()->findOrFail($studentId), (string) $request->user()->id);
                    }
                }

                return $group;
            });
        } catch (RuntimeException $exception) {
            return $this->error($exception->getMessage(), 422);
        }

        app(InAppNotificationService::class)->sendToRoles(
            [RoleEnum::ACADEMIC_ADMINISTRATOR->value],
            'approval',
            'Smart Group needs review',
            "{$group->name} was submitted by {$request->user()->name}.",
            'academic-smart-groups',
            ['groupId' => $group->id],
            $request->user()->id,
        );

        return $this->success(
            SmartGroupResource::make(
                $group->fresh()->load(['smartGroupRules', 'smartGroupMemberships.student', 'focusTopic', 'creator'])
                    ->loadCount('smartGroupMemberships'),
            ),
            'Smart Group submitted for Academic Administrator approval',
            201,
        );
    }

    public function scopeStudents(Request $request, InstructorScopeGuard $scopeGuard): JsonResponse
    {
        $this->authorize('create', MasteryGroup::class);

        $students = Student::query()
            ->whereIn('id', $scopeGuard->studentIdsInScope($request->user()))
            ->orderBy('full_name')
            ->get(['id', 'full_name', 'external_id']);

        return $this->success(['items' => $students], 'Scoped students retrieved successfully');
    }

    public function members(
        MutateSmartGroupMembersRequest $request,
        MasteryGroup $group,
        MutateSmartGroupMembers $action,
    ): JsonResponse {
        $this->authorize('update', $group);

        $student = Student::query()->findOrFail($request->validated('student_id'));
        $verb = $request->validated('action') ?? 'add';

        try {
            $verb === 'remove'
                ? $action->remove($group, $student, (string) $request->user()->id)
                : $action->add($group, $student, (string) $request->user()->id);
        } catch (RuntimeException $exception) {
            return $this->error($exception->getMessage(), 422);
        }

        if ($verb === 'add' && $student->user) {
            app(InAppNotificationService::class)->send(
                $student->user,
                'announcement',
                'Added to a Smart Group',
                "You were added to {$group->name} for targeted learning support.",
                'student-smart-groups',
                ['groupId' => $group->id],
            );
        }

        return $this->success(
            $this->present($group->fresh()),
            $verb === 'remove' ? 'Student removed from Smart Group' : 'Student added to Smart Group',
        );
    }

    public function update(UpdateSmartGroupRequest $request, MasteryGroup $group): JsonResponse
    {
        $this->authorize('update', $group);
        $this->assertEditable($group);

        if ($request->has('name')) {
            $group->name = $request->validated('name');
        }
        if ($request->has('purpose')) {
            $group->purpose = $request->validated('purpose');
        }
        if ($request->has('topic_id')) {
            $group->focus_topic_id = $request->validated('topic_id');
        }

        $group->save();

        return $this->success($this->present($group->fresh()), 'Smart Group updated');
    }

    public function destroy(MasteryGroup $group): JsonResponse
    {
        $this->authorize('delete', $group);
        $this->assertEditable($group);

        $group->delete();

        return $this->success(null, 'Smart Group deleted');
    }

    private function assertEditable(MasteryGroup $group): void
    {
        abort_unless(
            ($group->status?->value ?? $group->status) === GroupStatus::PENDING_APPROVAL->value,
            422,
            'Only groups awaiting approval can be changed.',
        );
    }

    private function present(MasteryGroup $group): SmartGroupResource
    {
        return SmartGroupResource::make(
            $group->load(['smartGroupRules', 'smartGroupMemberships.student', 'focusTopic', 'creator'])
                ->loadCount('smartGroupMemberships'),
        );
    }

    public function show(MasteryGroup $group): JsonResponse
    {
        $this->authorize('view', $group);

        return $this->success(
            SmartGroupResource::make($group->load([
                'smartGroupRules',
                'smartGroupEvaluations',
                'smartGroupMemberships',
            ])),
            'Smart group retrieved successfully'
        );
    }

    public function preview(
        PreviewSmartGroupRequest $request,
        PreviewSmartGroup $action,
        InstructorScopeGuard $scopeGuard,
    ): JsonResponse {
        $this->authorize('preview', MasteryGroup::class);
        $groupId = $request->validated('group_id');
        $scopeStudentIds = $scopeGuard->isPrivilegedAdmin($request->user())
            ? null
            : $scopeGuard->studentIdsInScope($request->user());

        if ($groupId) {
            $group = MasteryGroup::query()->findOrFail($groupId);
            $this->authorize('view', $group);
            $result = $action->handle($group, $scopeStudentIds);
        } else {
            $result = $action->handle([
                'operator' => $request->validated('operator'),
                'conditions' => $request->validated('conditions'),
            ], $scopeStudentIds);
        }

        return $this->success($result, 'Smart group preview generated successfully');
    }

    public function evaluate(
        MasteryGroup $group,
        EvaluateSmartGroup $action,
    ): JsonResponse {
        $this->authorize('evaluate', $group);
        abort_unless($group->status?->value === 'active', 409, 'Only approved Smart Groups can be evaluated.');
        $action->handle($group, 'manual');

        return $this->success([
            'id' => $group->id,
            'matched_count' => $group->smartGroupMemberships()->count(),
        ], 'Smart group evaluated successfully');
    }
}
