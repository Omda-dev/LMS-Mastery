<?php

namespace App\Http\Resources;

use App\Enums\RoleEnum;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AttemptAnswerResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $isStudent = $request->user()?->hasRole(RoleEnum::STUDENT->value);
        $released = $this->attempt?->released_at !== null;

        $payload = [
            'id' => $this->id,
            'form_item_id' => $this->form_item_id,
            'assessment_form_question_id' => $this->assessment_form_question_id,
            'question_version_id' => $this->question_version_id,
            'answer' => $this->answer,
            'grading_status' => $this->grading_status?->value ?? $this->grading_status,
        ];

        if ($this->relationLoaded('attempt')) {
            $student = $this->attempt?->student;
            $payload['attempt_id'] = $this->attempt?->id;
            $payload['assessment_title'] = $this->attempt?->assessment?->title;
            $payload['student'] = [
                'name' => $student?->full_name ?: $student?->user?->name,
                'email' => $student?->user?->email,
            ];
        }

        if (! $isStudent || $released) {
            $payload['marks_awarded'] = $this->marks_awarded;
            $payload['feedback'] = $this->feedback;
            $payload['graded_at'] = $this->graded_at?->toISOString();

            if (is_array($this->execution_result)) {
                $payload['execution_result'] = $isStudent
                    ? $this->studentSafeExecutionResult($this->execution_result)
                    : $this->execution_result;
            }
        }

        if (! $isStudent) {
            $prompt = $this->assessmentFormQuestion?->question_snapshot['prompt']
                ?? $this->assessmentFormQuestion?->question?->prompt
                ?? $this->questionVersion?->prompt
                ?? $this->formItem?->questionVersion?->prompt;

            $title = $this->assessmentFormQuestion?->question_snapshot['title']
                ?? $this->assessmentFormQuestion?->question?->title
                ?? $this->questionVersion?->title
                ?? $this->formItem?->questionVersion?->title;

            $qType = $this->deliveredQuestionType();
            // Canonical-identity migration: the AI grading service resolves
            // a question by its own question_bank.id (see
            // HttpAiGradingClient) — there is no separate ai_question_id any
            // more. This still correctly evaluates to false when there is no
            // linked Question at all.
            $questionId = $this->assessmentFormQuestion?->question?->getKey();

            $payload['prompt'] = $prompt;
            $payload['question_title'] = $title;
            $payload['question_type'] = $qType?->value;
            $payload['max_mark'] = $this->authoritativeMaxMark();
            $payload['is_ai_eligible'] = ! empty($questionId) && in_array($qType?->value, ['short_answer', 'open_response'], true);

            $pendingProposal = $this->relationLoaded('gradeProposals')
                ? $this->gradeProposals->first(fn ($p) => ($p->status?->value ?? $p->status) === 'pending')
                : $this->gradeProposals()->where('status', \App\Enums\GradeProposalStatus::PENDING->value)->latest()->first();

            if ($pendingProposal) {
                $payload['pending_proposal'] = [
                    'id' => $pendingProposal->id,
                    'proposed_marks' => $pendingProposal->proposed_marks,
                    'confidence' => $pendingProposal->confidence,
                    'why' => $pendingProposal->justification,
                    'model_version' => $pendingProposal->model_version,
                    'created_at' => $pendingProposal->created_at?->toISOString(),
                ];
            } else {
                $payload['pending_proposal'] = null;
            }
        }

        return $payload;
    }

    /**
     * Code V2. Even after release, a student's own execution_result must
     * never surface a hidden test's expected output or input, and must never
     * surface infrastructure detail (provider name, exception "reason"
     * strings) beyond a safe status label — Phase 8's "student-safe feedback"
     * requirement applies to this column exactly as it does to `feedback`.
     * Instructors/admins (the `! $isStudent` branch above) always see the
     * full, unredacted execution_result for grading review.
     */
    private function studentSafeExecutionResult(array $result): array
    {
        return [
            'status' => $result['outcome'] ?? null,
            'tests_total' => $result['tests_total'] ?? 0,
            'tests_passed' => $result['tests_passed'] ?? 0,
            'test_results' => collect($result['test_results'] ?? [])
                ->filter(fn ($test) => $test['visible'] ?? false)
                ->map(fn ($test) => [
                    'status' => $test['status'] ?? null,
                    'passed' => $test['passed'] ?? false,
                    'stdout' => $test['stdout'] ?? '',
                    'stderr' => $test['stderr'] ?? '',
                    'expected_output' => $test['expected_output'] ?? '',
                ])
                ->values()
                ->all(),
        ];
    }
}
