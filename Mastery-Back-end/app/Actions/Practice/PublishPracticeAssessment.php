<?php

namespace App\Actions\Practice;

use App\Enums\AssessmentStatus;
use App\Enums\AssessmentType;
use App\Models\Assessment;
use App\Models\AssessmentAudience;
use App\Models\AssessmentForm;
use App\Models\MasteryGroup;
use App\Models\Question;
use App\Models\Student;
use App\Support\AiServiceAccount;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Turns a set of practice questions into an assessment the student sits in the
 * exam player, rather than a separate practice screen.
 *
 * Practice used to be served by its own player reading questions by topic,
 * which meant a set could never be isolated — anything sharing the topic came
 * with it — and nothing it produced reached the assessments tab or the results
 * page. Materialising the set as an assessment with one form containing exactly
 * those questions makes the isolation structural: the form is the paper, and
 * there is no query by which one practice set can reach another's questions.
 *
 * The audience carries the ownership the assessment tables could not otherwise
 * express: a Smart Group set belongs to that group's members, a daily plan set
 * to the one student it was planned for.
 */
class PublishPracticeAssessment
{
    /**
     * @param  Collection<int, Question>|array<int, Question>  $questions
     */
    public function handle(
        string $title,
        iterable $questions,
        ?Student $student = null,
        ?MasteryGroup $group = null,
        ?int $createdBy = null,
        ?int $durationMinutes = null,
    ): ?Assessment {
        $questions = collect($questions)->filter()->unique('id')->values();

        // A paper with no questions is worse than no paper: it appears in the
        // assessments tab, opens, and shows nothing.
        if ($questions->isEmpty()) {
            return null;
        }

        if ($student === null && $group === null) {
            throw new \InvalidArgumentException('A practice assessment needs an audience: a student or a Smart Group.');
        }

        // assessments.created_by is NOT NULL, and a plan the AI generated on a
        // schedule has no person behind it. The machine account the AI already
        // acts under is the honest author — falling back to the student would
        // credit them with setting their own paper.
        $createdBy ??= AiServiceAccount::user()?->id;

        if ($createdBy === null) {
            throw new \RuntimeException(
                'No author for the practice assessment: pass one, or seed the '.AiServiceAccount::EMAIL.' account.'
            );
        }

        return DB::transaction(function () use ($title, $questions, $student, $group, $createdBy, $durationMinutes) {
            $assessment = Assessment::query()->create([
                'created_by' => $createdBy,
                'title' => $title,
                'type' => AssessmentType::PRACTICE_QUIZ->value,
                'status' => AssessmentStatus::PUBLISHED->value,
                // Practice never contributes to a grade. It does feed mastery,
                // which is measured from the answers themselves, not from
                // whether the paper was graded.
                'is_graded' => false,
                // One attempt, like the graded papers. Practice that could be
                // retaken would let a student lift their mastery — and leave
                // the remediation group — by repetition rather than learning.
                'attempt_limit' => 1,
                'max_attempts' => 1,
                'result_selection_rule' => 'latest',
                // The student is told how they did as soon as they submit;
                // remediation that waits for a release is not remediation.
                'result_release_mode' => 'immediate',
                'form_count' => 1,
                'randomize_item_order' => false,
                'randomize_option_order' => false,
                'duration_minutes' => $durationMinutes,
                'available_from' => now(),
            ]);

            $form = AssessmentForm::query()->create([
                'assessment_id' => $assessment->id,
                'form_index' => 1,
                'version' => 'A',
                'status' => 'ready',
            ]);

            foreach ($questions as $position => $question) {
                $mark = (float) ($question->default_points ?? $question->mark ?? 1);

                $form->formQuestions()->create([
                    'question_id' => $question->id,
                    'position' => $position + 1,
                    'option_order' => null,
                    'question_snapshot' => [
                        'version_at' => $question->updated_at?->toISOString(),
                        'content' => $question->content,
                        'prompt' => $question->content,
                        'type' => $question->type?->value ?? $question->type,
                        'status' => $question->status?->value ?? $question->status,
                        'topic_id' => $question->topic_id,
                        'difficulty' => $question->difficulty?->value ?? $question->difficulty,
                        'marks' => $mark,
                        'options' => $question->optionValues(),
                        'answer_key' => Question::normalizeAnswerKey($question->correct_answer),
                        'explanation' => $question->explanation,
                    ],
                    'points' => $mark,
                ]);
            }

            AssessmentAudience::query()->create([
                'assessment_id' => $assessment->id,
                'audience_type' => $student !== null
                    ? AssessmentAudience::TYPE_STUDENT
                    : AssessmentAudience::TYPE_MASTERY_GROUP,
                'student_id' => $student?->id,
                'mastery_group_id' => $student !== null ? null : $group?->id,
            ]);

            return $assessment;
        });
    }
}
