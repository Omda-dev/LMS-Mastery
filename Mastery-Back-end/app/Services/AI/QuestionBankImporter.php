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
 * into the canonical `question_bank` row — no GET, no QB approval, no second
 * button.
 *
 * Canonical-identity migration: the AI service already creates each
 * question_bank row itself during generation (AI/QB
 * app/api/question_bank.py's generate_questions_directly_to_bank()) and
 * returns that row's own id as the response item's `id` — this importer
 * therefore claims/updates that EXACT row by its primary key
 * (QuestionBankQuestionMapper::toAttributes() returns it under the `id`
 * key), it never creates a second, separately-identified Laravel row for
 * the same question. There is no ai_question_id column any more — see the
 * schema/model/FK migration steps that preceded this one.
 *
 * Per generated item:
 *   - not matched to a requested module      -> skip (unmatched_module)
 *   - unsupported type (coding, ...)          -> skip (unsupported_type)
 *   - mapping failure                         -> skip (mapper's reason)
 *   - same id twice in this one response      -> skip (duplicate_in_response)
 *   - already claimed by Laravel (topic_id
 *     already set on that question_bank row)  -> skip (already_imported) —
 *        never touched again; Laravel + QuestionReview own that row from
 *        then on. topic_id is the signal, not "row exists" — the AI service
 *        itself already creates the row (with topic_id always NULL, since
 *        topic_id is a Laravel-only concept it never writes), so a row
 *        existing is normal and expected even before Laravel ever imports
 *        it; topic_id being non-null is the only reliable, AI-independent
 *        proof Laravel has already claimed this exact row (verified
 *        directly against the live question_bank data before choosing this
 *        signal — created_by is already populated by the AI service itself
 *        on every row, so it is NOT a usable signal here).
 *   - otherwise -> Question::updateOrCreate(['id' => ...], $attrs)
 *        (source = ai, status = $initialStatus) — updates the AI's own row
 *        in place the first time it is claimed; every attribute NOT in
 *        $attrs (module_id, session_id, subtype, rubric, coding_config,
 *        source_references, ...) is left exactly as the AI service wrote
 *        it.
 *
 * A duplicate-key error on the very first claim of a given id (two
 * concurrent imports racing on the same freshly-generated question) is
 * still race-safe: caught below and reported as already_imported, exactly
 * as the prior unique-constraint-based guard did.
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

            $key = $attrs['id'];

            // Same id twice in this one response.
            if (isset($seen[$key])) {
                $skipped[] = ['ai_question_id' => $key, 'reason' => 'duplicate_in_response'];
                continue;
            }
            $seen[$key] = true;

            // Already claimed by Laravel on an earlier generation. The AI
            // service always creates this exact question_bank row itself
            // (topic_id NULL, since topic_id is a Laravel-only concept) —
            // so the row existing is normal even on a first-ever import.
            // topic_id being non-null is the one reliable signal Laravel
            // itself already claimed it; from then on Laravel +
            // QuestionReview are authoritative and regeneration must not
            // touch its content, status, options, difficulty, marks or topic.
            $existing = Question::query()->find($key, ['id', 'status', 'topic_id']);
            if ($existing && $existing->topic_id !== null) {
                $skipped[] = [
                    'ai_question_id' => $key,
                    'reason' => 'already_imported',
                    'question_id' => $existing->id,
                    'status' => $existing->status?->value,
                ];
                continue;
            }

            try {
                $question = DB::transaction(fn () => Question::query()->updateOrCreate(['id' => $key], $attrs));
            } catch (UniqueConstraintViolationException) {
                // Race: another request claimed the same id between our check
                // and this write.
                $race = Question::query()->find($key, ['id', 'status']);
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
