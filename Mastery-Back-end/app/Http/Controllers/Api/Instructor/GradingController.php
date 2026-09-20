<?php

namespace App\Http\Controllers\Api\Instructor;

use App\Actions\Grading\CorrectGrade;
use App\Actions\Grading\FinalizeAttemptGrading;
use App\Actions\Grading\GradeWithRubric;
use App\Enums\GradeProposalStatus;
use App\Enums\GradingSource;
use App\Enums\GradingStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Instructor\CorrectGradeRequest;
use App\Http\Requests\Api\Instructor\GradeAttemptAnswerRequest;
use App\Http\Resources\AttemptAnswerResource;
use App\Http\Resources\AttemptResource;
use App\Models\Attempt;
use App\Models\AttemptAnswer;
use App\Models\Student;
use App\Support\InstructorScopeGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class GradingController extends Controller
{
    public function __construct(
        private readonly InstructorScopeGuard $scopeGuard,
        private readonly FinalizeAttemptGrading $finalizer,
    ) {
    }

    public function queue(Request $request): JsonResponse
    {
        $this->authorize('viewAny', \App\Models\GradeProposal::class);

        $query = AttemptAnswer::query()
            ->with([
                'attempt.student.user',
                'attempt.assessment',
                'formItem.questionVersion',
                'assessmentFormQuestion.question',
                'questionVersion',
                'gradeProposals' => fn ($q) => $q->where('status', \App\Enums\GradeProposalStatus::PENDING->value)->latest(),
            ])
            ->whereIn('grading_status', [
                GradingStatus::PENDING->value,
                GradingStatus::REVIEW_REQUIRED->value,
            ])
            ->latest();

        $perPage = max(1, min((int) $request->integer('per_page', 15), 100));

        if (! $this->scopeGuard->isPrivilegedAdmin($request->user())) {
            $studentIds = $this->scopeGuard->studentIdsInScope($request->user());
            if ($studentIds === []) {
                return $this->success([
                    'items' => [],
                    'meta' => [
                        'current_page' => 1,
                        'last_page' => 1,
                        'per_page' => $perPage,
                        'total' => 0,
                    ],
                ], 'Grading queue retrieved successfully');
            }

            $query->whereHas(
                'attempt',
                fn ($attempt) => $attempt->whereIn('student_id', $studentIds)
            );
        }

        $answers = $query->paginate($perPage);

        return $this->success([
            'items' => AttemptAnswerResource::collection($answers)->resolve(),
            'meta' => [
                'current_page' => $answers->currentPage(),
                'last_page' => $answers->lastPage(),
                'per_page' => $answers->perPage(),
                'total' => $answers->total(),
            ],
        ], 'Grading queue retrieved successfully');
    }

    public function studentAttempts(Request $request, Student $student): JsonResponse
    {
        abort_unless(
            $this->scopeGuard->canAccessStudent($request->user(), $student),
            403,
            'Forbidden.'
        );

        $attempts = Attempt::query()
            ->where('student_id', $student->id)
            ->with([
                'assessment.blueprint',
                'answers.attempt.student.user',
                'answers.attempt.assessment',
                'answers.formItem.questionVersion',
                'answers.assessmentFormQuestion.question',
                'answers.questionVersion',
                'answers.gradeProposals' => fn ($q) => $q->where('status', GradeProposalStatus::PENDING->value)->latest(),
            ])
            ->latest('started_at')
            ->latest('created_at')
            ->get();

        return $this->success([
            'items' => AttemptResource::collection($attempts)->resolve(),
        ], 'Student attempts retrieved successfully');
    }

    public function grade(
        GradeAttemptAnswerRequest $request,
        AttemptAnswer $answer,
        GradeWithRubric $rubricAction,
    ): AttemptAnswerResource {
        $this->authorize('grade', $answer);
        $criteria = $request->validated('criteria');

        if (! empty($criteria)) {
            $gradedAnswer = $rubricAction->handle(
                $answer,
                $criteria,
                (string) auth()->id(),
                $request->validated('feedback')
            );

            // Same finalization reconciliation as the flat-marks path below
            // — a rubric-graded open_response answer can just as easily be
            // the LAST outstanding one on its attempt.
            if ($gradedAnswer->attempt) {
                $this->finalizer->handle($gradedAnswer->attempt);
            }

            return new AttemptAnswerResource($gradedAnswer->refresh());
        }

        $marks = (float) $request->validated('marks_awarded');

        // Form-specific max-mark enforcement (audit Step 14): the
        // authoritative maximum is always assessment_form_questions.points.
        $maxMark = $answer->authoritativeMaxMark();
        if ($maxMark !== null && $marks > $maxMark) {
            throw ValidationException::withMessages([
                'marks_awarded' => ["Marks awarded cannot exceed the maximum mark for this question ({$maxMark})."],
            ]);
        }

        DB::transaction(function () use ($answer, $marks, $request) {
            $answer->update([
                'marks_awarded' => $marks,
                'grading_status' => GradingStatus::MANUALLY_GRADED,
                'grading_source' => GradingSource::MANUAL,
                'graded_by' => auth()->id(),
                'graded_at' => now(),
                'feedback' => $request->validated('feedback') ?? $answer->feedback,
            ]);
        });

        // AI-assisted grading integration (audit Step 15): manual grading
        // may have just resolved the LAST outstanding answer on its attempt.
        $answer->refresh();
        if ($answer->attempt) {
            $this->finalizer->handle($answer->attempt);
        }

        return new AttemptAnswerResource($answer->refresh());
    }

    public function correct(
        CorrectGradeRequest $request,
        AttemptAnswer $answer,
        CorrectGrade $action,
    ): AttemptAnswerResource {
        $this->authorize('correct', $answer);
        $updated = $action->handle(
            $answer,
            (float) $request->validated('marks_awarded'),
            (string) auth()->id(),
            $request->validated('reason')
        );

        return new AttemptAnswerResource($updated);
    }

    public function requestAiProposal(
        Request $request,
        AttemptAnswer $answer,
        \App\Actions\Grading\CreateGradeProposal $action,
    ): JsonResponse {
        $this->authorize('grade', $answer);

        if (! in_array($answer->grading_status, [GradingStatus::PENDING, GradingStatus::REVIEW_REQUIRED], true)) {
            return response()->json([
                'message' => 'Answer is already graded or not pending review.',
            ], 422);
        }

        $proposal = $action->handle($answer);

        if (! $proposal) {
            return response()->json([
                'message' => 'Unable to generate AI proposal for this question (question may not be eligible, has no ai_question_id, or AI service declined).',
            ], 422);
        }

        return $this->success(
            new \App\Http\Resources\GradeProposalResource($proposal),
            'AI grade proposal created successfully'
        );
    }
}
