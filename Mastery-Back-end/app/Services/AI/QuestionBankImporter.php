<?php

namespace App\Services\AI;

use App\Enums\QuestionStatus;
use App\Exceptions\QuestionBankMappingException;
use App\Models\Question;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Imports the questions returned inline by POST /api/question-bank/generate
 * straight into canonical `questions` — no GET, no QB approval, no second button.
 *
 * Per generated item:
 *   - not matched to a requested module     -> skip (unmatched_module)
 *   - unsupported type (coding, ...)         -> skip (unsupported_type)
 *   - mapping failure                        -> skip (mapper's reason)
 *   - same id twice in this one response     -> skip (duplicate_in_response)
 *   - an ai_question_id row already exists   -> skip (already_imported) — never
 *        touched; Laravel + QuestionReview own that row from then on
 *   - otherwise -> Question::create (source = ai, status = $initialStatus)
 *
 * The unique constraint on questions.ai_question_id makes the "already exists"
 * check race-safe: a concurrent insert surfaces as UniqueConstraintViolationException
 * and is also reported as already_imported, never as a new import.
 *
 * No approve/reject call is made anywhere; governance review-state transitions
 * (in_review -> approved/rejected via QuestionReviewController::decide()) stay
 * the sole responsibility of QuestionReview. Generation-acceptance workflow:
 * the caller decides the initial status (see import()'s $initialStatus param)
 * — DirectQuestionGenerationController requests DRAFT so the generating
 * Instructor/Academic can edit/accept in the results modal first
 * (QuestionController::acceptGenerated() performs the separate, later
 * draft -> in_review transition); every other caller keeps the long-standing
 * default of importing straight to IN_REVIEW.
 */
class QuestionBankImporter
{
    public function __construct(private readonly QuestionBankQuestionMapper $mapper)
    {
    }

    /**
     * Marks audit: this importer never assigns an assessment-specific mark
     * to a question it creates — every imported question keeps the AI's own
     * per-question `mark` (QuestionBankQuestionMapper::toAttributes()) as its
     * bank-wide base/default, identical to manual authoring and direct
     * Question Bank generation. An earlier revision accepted an optional
     * per-difficulty mark-allocation queue here and overwrote the mark on
     * newly created rows with it; that was reverted because it made an
     * assessment-specific allocation a PERMANENT property of the shared
     * Question row, biasing every future assembly (any assessment) that
     * reuses this question — not just the one that triggered generation. See
     * AiQuestionGenerationController's class docblock for the full audit.
     * The assessment-specific mark for a question actually delivered in a
     * form lives on `assessment_form_questions.points` /
     * `question_snapshot.marks`, set independently by
     * DeterministicAssemblyService at assembly time — untouched by this class.
     */
    public function import(array $aiResponse, QuestionBankGenerationPlan $plan, User $user, QuestionStatus $initialStatus = QuestionStatus::IN_REVIEW): QuestionBankImportResult
    {
        /** @var list<mixed> $items */
        $items = is_array($aiResponse['questions'] ?? null) ? $aiResponse['questions'] : [];

        $imported = new Collection();
        $skipped = [];
        $seen = [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                $skipped[] = ['reason' => 'invalid_item'];
                continue;
            }

            $aiQuestionId = isset($item['id']) ? (string) $item['id'] : null;
            $moduleId = (string) ($item['module_id'] ?? '');
            $topic = $plan->rowTargets[$moduleId] ?? null;

            if (! $topic) {
                $skipped[] = ['ai_question_id' => $aiQuestionId, 'reason' => 'unmatched_module', 'detail' => "module {$moduleId}"];
                continue;
            }

            if (! $this->mapper->supports($item)) {
                $skipped[] = ['ai_question_id' => $aiQuestionId, 'reason' => 'unsupported_type', 'detail' => $item['type'] ?? null];
                continue;
            }

            try {
                $attrs = $this->mapper->toAttributes($item, $topic, (int) $user->id, $initialStatus);
            } catch (QuestionBankMappingException $e) {
                $skipped[] = ['ai_question_id' => $aiQuestionId, 'reason' => $e->reason, 'detail' => $e->getMessage()];
                continue;
            }

            $key = $attrs['ai_question_id'];

            // Same id twice in this one response.
            if (isset($seen[$key])) {
                $skipped[] = ['ai_question_id' => $key, 'reason' => 'duplicate_in_response'];
                continue;
            }
            $seen[$key] = true;

            // Already imported by an earlier generation. Laravel + QuestionReview
            // are authoritative for that row now — regeneration must not touch its
            // content, status, options, difficulty, marks or topic.
            $existing = Question::query()->where('ai_question_id', $key)->first(['id', 'status']);
            if ($existing) {
                $skipped[] = [
                    'ai_question_id' => $key,
                    'reason' => 'already_imported',
                    'question_id' => $existing->id,
                    'status' => $existing->status?->value,
                ];
                continue;
            }

            try {
                $question = DB::transaction(fn () => Question::create($attrs));
            } catch (UniqueConstraintViolationException) {
                // Race: another request created the same ai_question_id between our
                // check and this insert. The unique constraint is the guard.
                $race = Question::query()->where('ai_question_id', $key)->first(['id', 'status']);
                $skipped[] = [
                    'ai_question_id' => $key,
                    'reason' => 'already_imported',
                    'question_id' => $race?->id,
                    'status' => $race?->status?->value,
                ];
                continue;
            } catch (Throwable $e) {
                Log::warning('[QuestionBank] failed to persist an imported question', [
                    'ai_question_id' => $key,
                    'error' => $e->getMessage(),
                ]);
                $skipped[] = ['ai_question_id' => $key, 'reason' => 'persist_failed'];
                continue;
            }

            $imported->push($question->fresh(['topic']));
        }

        return new QuestionBankImportResult(
            requested: $plan->totalRequested,
            generated: count($items),
            imported: $imported,
            skipped: $skipped,
        );
    }
}
