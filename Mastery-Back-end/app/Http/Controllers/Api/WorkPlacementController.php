<?php

namespace App\Http\Controllers\Api;

use App\Enums\RoleEnum;
use App\Http\Controllers\Controller;
use App\Models\AcademicNode;
use App\Models\AcademicScopeAssignment;
use App\Models\Assessment;
use App\Models\Assignment;
use App\Models\WorkPlacement;
use App\Services\Notifications\InAppNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class WorkPlacementController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->authorizeInstructor($request);
        $nodes = AcademicNode::query()->with(['parent.parent', 'placements.assessment', 'placements.assignment', 'placements.creator'])->orderByRaw("CASE level WHEN 'diploma' THEN 1 WHEN 'course' THEN 2 ELSE 3 END")->get();

        return $this->success(['items' => $nodes->map(fn ($node) => $this->nodeData($node))], 'Academic work placements retrieved successfully');
    }

    public function createNode(Request $request): JsonResponse
    {
        abort_unless($request->user()->hasRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value), 403);
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:25'],
            'level' => ['required', Rule::in(['diploma', 'course', 'session'])],
            'parent_id' => ['nullable', 'uuid', 'exists:academic_nodes,id'],
        ]);
        $parent = isset($validated['parent_id']) ? AcademicNode::find($validated['parent_id']) : null;
        $expectedParent = ['diploma' => null, 'course' => 'diploma', 'session' => 'course'][$validated['level']];
        if (($expectedParent === null && $parent) || ($expectedParent !== null && $parent?->level !== $expectedParent)) {
            return $this->error("{$validated['level']} requires ".($expectedParent ?: 'no').' parent.', 422, ['parent_id' => ['Invalid academic parent level.']]);
        }
        $node = AcademicNode::create($validated);

        return $this->success($this->nodeData($node->load('parent.parent', 'placements')), 'Academic level created successfully', 201);
    }

    public function attach(Request $request, AcademicNode $node, string $kind): JsonResponse
    {
        $this->authorizeInstructor($request);
        abort_unless(in_array($kind, ['quiz', 'assignment'], true), 404);
        $validated = $request->validate(['name' => ['required', 'string', 'max:255']]);
        if ($kind === 'quiz' && $node->level !== 'session') {
            return $this->error('A quiz can only be attached at session level.', 422);
        }
        if ($kind === 'quiz' && $node->placements()->where('work_type', 'quiz')->exists()) {
            return $this->error('A session can have no more than one quiz definition.', 422);
        }

        $placement = DB::transaction(function () use ($request, $node, $kind, $validated) {
            if ($kind === 'quiz') {
                $assessment = Assessment::create([
                    'created_by' => $request->user()->id, 'title' => $validated['name'], 'type' => 'session_quiz',
                    'is_graded' => true, 'status' => 'draft', 'personalization_enabled' => false,
                ]);
                return $node->placements()->create(['work_type' => 'quiz', 'assessment_id' => $assessment->id, 'created_by' => $request->user()->id, 'status' => 'draft']);
            } else {
                $assignment = Assignment::create(['created_by' => $request->user()->id, 'title' => $validated['name'], 'status' => 'draft']);
                return $node->placements()->create(['work_type' => 'assignment', 'assignment_id' => $assignment->id, 'created_by' => $request->user()->id, 'status' => 'draft']);
            }
        });

        if ($request->user()->hasRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value)) {
            $placement->update(['status' => 'approved', 'reviewed_by' => $request->user()->id, 'reviewed_at' => now()]);
        }

        return $this->success($this->nodeData($node->fresh()->load(['parent.parent', 'placements.assessment', 'placements.assignment'])), ucfirst($kind).' attached successfully', 201);
    }

    public function updateStatus(Request $request, WorkPlacement $placement): JsonResponse
    {
        $this->authorizeInstructor($request);
        abort_unless($request->user()->hasRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value), 403, 'Only an Academic Administrator can publish or close approved work.');
        $validated = $request->validate(['status' => ['required', Rule::in(['published', 'closed'])]]);
        abort_unless($placement->status === 'approved' || $validated['status'] === 'closed', 422, 'Academic approval is required before publishing.');
        $placement->update($validated);
        $placement->assessment?->update(['status' => $validated['status'] === 'published' ? 'published' : ($validated['status'] === 'closed' ? 'closed' : 'draft')]);
        $placement->assignment?->update(['status' => $validated['status']]);

        if ($validated['status'] === 'published') {
            $page = $placement->work_type === 'quiz' ? 'assessments' : 'assignments';
            $label = ucfirst($placement->work_type);
            app(InAppNotificationService::class)->sendToUsers(
                $this->studentsInPlacementScope($placement),
                'announcement',
                "New {$label} available",
                "{$this->workName($placement)} is now available in your learning workspace.",
                $page,
                ['placementId' => $placement->id],
            );
        }

        return $this->success(['id' => $placement->id, 'status' => $placement->status], 'Work status updated successfully');
    }

    public function submitForReview(Request $request, WorkPlacement $placement): JsonResponse
    {
        $this->authorizeInstructor($request);
        $this->authorizePlacementOwner($request, $placement);
        abort_unless(in_array($placement->status, ['draft', 'rejected'], true), 422, 'Only Draft or Rejected work can be submitted for review.');
        $placement->update(['status' => 'in_review', 'reviewed_by' => null, 'reviewed_at' => null, 'rejection_reason' => null]);
        app(InAppNotificationService::class)->sendToRoles([RoleEnum::ACADEMIC_ADMINISTRATOR->value], 'approval', ucfirst($placement->work_type).' needs approval', "{$this->workName($placement)} was submitted by {$request->user()->name}.", 'work-placement', ['placementId' => $placement->id], $request->user()->id);
        return $this->success($this->placementData($placement->fresh()->load(['assessment', 'assignment', 'creator'])), 'Work submitted for Academic review');
    }

    public function review(Request $request, WorkPlacement $placement): JsonResponse
    {
        abort_unless($request->user()->hasRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value), 403);
        abort_unless($placement->status === 'in_review', 422, 'Only work in review can be decided.');
        $validated = $request->validate(['decision' => ['required', Rule::in(['approve', 'reject'])], 'reason' => ['nullable', 'string', 'max:1000', 'required_if:decision,reject']]);
        $approved = $validated['decision'] === 'approve';
        $placement->update(['status' => $approved ? 'approved' : 'rejected', 'reviewed_by' => $request->user()->id, 'reviewed_at' => now(), 'rejection_reason' => $approved ? null : $validated['reason']]);
        app(InAppNotificationService::class)->send($placement->creator, 'approval', $approved ? ucfirst($placement->work_type).' approved' : ucfirst($placement->work_type).' rejected', $approved ? "{$this->workName($placement)} is approved and ready for publishing." : "{$this->workName($placement)} needs changes. Reason: {$validated['reason']}", 'work-placement', ['placementId' => $placement->id]);
        return $this->success($this->placementData($placement->fresh()->load(['assessment', 'assignment', 'creator'])), $approved ? 'Work approved' : 'Work rejected');
    }

    public function update(Request $request, WorkPlacement $placement): JsonResponse
    {
        $this->authorizeInstructor($request);
        $this->authorizePlacementOwner($request, $placement);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
        ]);

        DB::transaction(function () use ($placement, $validated): void {
            if ($placement->work_type === 'quiz') {
                $placement->assessment?->update(['title' => trim($validated['name'])]);
            } else {
                $placement->assignment?->update(['title' => trim($validated['name'])]);
            }
        });

        return $this->success(
            ['id' => $placement->id, 'name' => $placement->assessment?->fresh()?->title ?? $placement->assignment?->fresh()?->title],
            'Work item updated successfully'
        );
    }

    public function destroy(Request $request, WorkPlacement $placement): JsonResponse
    {
        $this->authorizeInstructor($request);
        $this->authorizePlacementOwner($request, $placement);
        abort_if($placement->status === 'published', 409, 'Published work must be closed before it can be deleted.');

        $id = $placement->id;
        DB::transaction(function () use ($placement): void {
            $assessment = $placement->assessment;
            $assignment = $placement->assignment;
            $placement->delete();
            $assessment?->delete();
            $assignment?->delete();
        });

        return $this->success(['id' => $id, 'deleted' => true], 'Work item deleted successfully');
    }

    private function nodeData(AcademicNode $node): array
    {
        $parents = collect([$node->parent?->parent?->title, $node->parent?->title])->filter()->values();

        return [
            'id' => $node->id, 'title' => $node->title, 'level' => $node->level, 'status' => $node->status,
            'parent_id' => $node->parent_id, 'parent' => $node->parent?->title, 'path' => $parents->push($node->title)->implode(' / '),
            'quiz' => optional($node->placements->firstWhere('work_type', 'quiz'), fn ($item) => $this->placementData($item)),
            'assignments' => $node->placements->where('work_type', 'assignment')->values()->map(fn ($item) => $this->placementData($item)),
        ];
    }

    private function placementData(WorkPlacement $placement): array
    {
        return ['id' => $placement->id, 'name' => $this->workName($placement), 'status' => $placement->status, 'created_by' => $placement->created_by, 'creator_name' => $placement->creator?->name, 'rejection_reason' => $placement->rejection_reason];
    }

    private function workName(WorkPlacement $placement): string
    {
        return (string) ($placement->assessment?->title ?? $placement->assignment?->title ?? ucfirst($placement->work_type));
    }

    private function studentsInPlacementScope(WorkPlacement $placement): iterable
    {
        $node = $placement->academicNode()->with('parent.parent')->first();
        $diplomaId = $node?->level === 'diploma'
            ? $node->id
            : ($node?->parent?->level === 'diploma' ? $node->parent_id : $node?->parent?->parent_id);

        if (! $diplomaId) {
            return [];
        }

        return AcademicScopeAssignment::query()
            ->where('diploma_node_id', $diplomaId)
            ->with('user')
            ->get()
            ->map(fn (AcademicScopeAssignment $scope) => $scope->user)
            ->filter(fn ($user) => $user?->hasRole(RoleEnum::STUDENT->value));
    }

    private function authorizeInstructor(Request $request): void
    {
        abort_unless($request->user()->hasAnyRole([
            RoleEnum::INSTRUCTOR->value,
            RoleEnum::ACADEMIC_ADMINISTRATOR->value,
        ]), 403);
    }

    private function authorizePlacementOwner(Request $request, WorkPlacement $placement): void
    {
        abort_unless(
            $request->user()->hasRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value)
            || (string) $placement->created_by === (string) $request->user()->id,
            403
        );
    }
}
