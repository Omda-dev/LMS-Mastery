<?php

namespace App\Http\Controllers\Api;

use App\Enums\AssessmentStatus;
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
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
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

        // MST-72 step 1: a quiz attach may now optionally name an EXISTING
        // Assessment Builder assessment instead of `name`-ing a brand-new
        // one — see the `$existingAssessment` block below. Scoped to
        // `kind === 'quiz'` only (assignments keep their exact previous
        // validation: `name` stays plain `required`, and `assessment_id` is
        // not even a recognised field for that branch).
        $rules = ['name' => ['required', 'string', 'max:255']];
        if ($kind === 'quiz') {
            $rules['name'] = ['required_without:assessment_id', 'nullable', 'string', 'max:255'];
            $rules['assessment_id'] = ['sometimes', 'uuid', Rule::exists('assessments', 'id')];
        } else {
            // Assignment definition fields (MST-72): the scenario/instructions
            // and an optional due date, both already part of the `assignments`
            // table and of the (otherwise unreachable) instructor assignment
            // contract — exposed here since this attach() endpoint is the only
            // Assignment-creation path actually wired to the frontend.
            $rules['description'] = ['sometimes', 'nullable', 'string', 'max:20000'];
            $rules['due_at'] = ['sometimes', 'nullable', 'date'];
            $rules['attachments'] = ['sometimes', 'nullable', 'array'];
            $rules['attachments.*'] = [
                'file', 'max:51200',
                'extensions:pdf,doc,docx,ppt,pptx,xlsx,txt,md,zip,png,jpg,jpeg,gif',
            ];
        }
        $validator = Validator::make($request->all(), $rules);
        if ($kind === 'assignment') {
            // Same content-based checks StoreLearningMaterialRequest::withValidator()
            // already applies for instructor-uploaded files (empty files, dangerous
            // executable MIME types, PDF extension/content consistency) — reused
            // here rather than trusting the `extensions:` rule above alone, which
            // only checks the client-supplied extension, not the actual content.
            $validator->after(fn ($validator) => $this->rejectDangerousAssignmentAttachments(
                $validator,
                $request->file('attachments') ?: []
            ));
        }
        $validated = $validator->validate();

        if ($kind === 'quiz' && $node->level !== 'session') {
            return $this->error('A quiz can only be attached at session level.', 422);
        }
        if ($kind === 'quiz' && $node->placements()->where('work_type', 'quiz')->exists()) {
            return $this->error('A session can have no more than one quiz definition.', 422);
        }

        $existingAssessment = null;
        if ($kind === 'quiz' && ! empty($validated['assessment_id'])) {
            $existingAssessment = Assessment::findOrFail($validated['assessment_id']);

            if ($existingAssessment->type->value !== 'session_quiz') {
                return $this->error('Only a session_quiz assessment can be attached to a session.', 422);
            }

            // Same authorization AssessmentManagementController::update()
            // already uses for this exact assessment (AssessmentPolicy::update:
            // Academic Administrator always, Instructor only their own
            // assessment) — the placement-level role check above
            // (authorizeInstructor) only proves the caller may manage SOME
            // placement; it says nothing about whether they may reuse THIS
            // specific assessment, which could belong to a different
            // instructor.
            Gate::authorize('update', $existingAssessment);

            // Same editable-status set AssessmentManagementController::update()
            // already enforces for this assessment (DRAFT/REJECTED, plus
            // IN_REVIEW for an Academic Administrator) — an assessment
            // already locked by approval, publication, or closure must not
            // be pulled into a brand-new placement behind that state.
            $attachableStatuses = [AssessmentStatus::DRAFT, AssessmentStatus::REJECTED];
            if ($request->user()->hasRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value)) {
                $attachableStatuses[] = AssessmentStatus::IN_REVIEW;
            }
            if (! in_array($existingAssessment->status, $attachableStatuses, true)) {
                return $this->error('This assessment can no longer be attached to a session (locked by review, publication, or closure).', 422);
            }

            // An assessment already linked to a placement must not be linked
            // to a second one — updateStatus() below writes the placement's
            // decision straight onto the shared assessment row, so two
            // placements pointing at the same assessment would silently
            // publish/close both at once from either one being actioned.
            if (WorkPlacement::query()->where('assessment_id', $existingAssessment->id)->exists()) {
                return $this->error('This assessment is already attached to a placement.', 422);
            }
        }

        $placement = DB::transaction(function () use ($request, $node, $kind, $validated, $existingAssessment) {
            if ($kind === 'quiz') {
                $assessment = $existingAssessment ?? Assessment::create([
                    'created_by' => $request->user()->id, 'title' => $validated['name'], 'type' => 'session_quiz',
                    'is_graded' => true, 'status' => 'draft',
                ]);
                return $node->placements()->create(['work_type' => 'quiz', 'assessment_id' => $assessment->id, 'created_by' => $request->user()->id, 'status' => 'draft']);
            } else {
                $assignment = Assignment::create([
                    'created_by' => $request->user()->id,
                    'title' => $validated['name'],
                    'description' => $validated['description'] ?? null,
                    'due_at' => $validated['due_at'] ?? null,
                    'status' => 'draft',
                ]);

                foreach ($request->file('attachments', []) as $file) {
                    $extension = $file->getClientOriginalExtension();
                    $storedPath = 'assignment-attachments/'.Str::uuid()->toString().($extension !== '' ? '.'.$extension : '');
                    Storage::disk('local')->put($storedPath, file_get_contents($file->getRealPath()));

                    $assignment->attachments()->create([
                        'uploaded_by' => $request->user()->id,
                        'original_name' => $file->getClientOriginalName(),
                        'disk' => 'local',
                        'path' => $storedPath,
                        'mime_type' => $file->getMimeType(),
                        'size_bytes' => $file->getSize(),
                    ]);
                }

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
        $attachments = $placement->assignment?->attachments()->get() ?? collect();

        DB::transaction(function () use ($placement): void {
            $assessment = $placement->assessment;
            $assignment = $placement->assignment;
            $placement->delete();
            $assessment?->delete();
            $assignment?->delete();
        });

        // The assignment_attachments rows are already gone (cascadeOnDelete),
        // taking their disk/path with them — clean up the physical files now,
        // the same post-transaction, best-effort way
        // LearningMaterialController::finalizeMaterialDeletion() does. Storage's
        // local disk delete() does not throw when a file is already missing.
        foreach ($attachments as $attachment) {
            Storage::disk($attachment->disk)->delete($attachment->path);
        }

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
        // `id` stays the WorkPlacement's own id — every lifecycle/edit/delete/
        // review endpoint keys off it and must keep doing so. `assignment_id`/
        // `assessment_id` are additive: the real underlying record ids, needed
        // by endpoints that operate on the Assignment (or Assessment) itself
        // rather than on the placement (e.g. GET .../assignments/{assignment}/submissions).
        return ['id' => $placement->id, 'assignment_id' => $placement->assignment_id, 'assessment_id' => $placement->assessment_id, 'name' => $this->workName($placement), 'status' => $placement->status, 'created_by' => $placement->created_by, 'creator_name' => $placement->creator?->name, 'rejection_reason' => $placement->rejection_reason];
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

    /**
     * Mirrors StoreLearningMaterialRequest::withValidator()'s file checks
     * (same dangerous-MIME list, same empty-file rejection, same PDF
     * extension/content consistency check), scoped to `attachments.*`.
     */
    private function rejectDangerousAssignmentAttachments($validator, array $files): void
    {
        $dangerousMimes = [
            'application/x-dosexec',
            'application/x-msdownload',
            'application/x-executable',
            'application/x-elf',
            'application/x-sharedlib',
            'application/x-mach-binary',
            'application/octet-stream-executable',
        ];

        foreach ($files as $file) {
            if (! $file instanceof \Illuminate\Http\UploadedFile) {
                continue;
            }

            if ($file->getSize() <= 0) {
                $validator->errors()->add('attachments', 'Empty files cannot be uploaded as assignment attachments.');
                return;
            }

            $mime = strtolower((string) $file->getMimeType());
            if (in_array($mime, $dangerousMimes, true)) {
                $validator->errors()->add('attachments', 'Executable and binary program files are not allowed.');
                return;
            }

            $ext = strtolower($file->getClientOriginalExtension());
            if ($ext === 'pdf' && ! str_contains($mime, 'pdf') && ! str_contains($mime, 'octet-stream')) {
                $validator->errors()->add('attachments', 'The uploaded file content does not match a valid PDF document.');
                return;
            }
        }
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
