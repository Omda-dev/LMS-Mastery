<?php

namespace App\Http\Requests\Api\Question;

use App\Enums\QuestionType;
use App\Exceptions\QuestionBankTargetException;
use App\Models\Topic;
use App\Services\AI\QuestionBankTargetResolver;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Validator;

/**
 * Body for POST /api/questions/generate (direct Question Bank generation).
 *
 * Phase QB-UX-3: multi-topic. Frontend vocabulary only — no AI terms
 * ("normal") are accepted or returned.
 *
 * {
 *   "academic_context": {
 *     "topics": [
 *       { "topic_id": "<uuid>", "session_ids": ["1_0"], "difficulty": { "easy": 2, "medium": 3, "hard": 1 } },
 *       { "topic_id": "<uuid>", "session_ids": [],      "difficulty": { "easy": 1, "medium": 2, "hard": 1 } }
 *     ]
 *   },
 *   "total_questions": 10,
 *   "types": { "single_choice": 4, "multiple_response": 2, "true_false": 2, "short_answer": 1, "open_response": 1, "numeric": 1, "code": 1 }
 * }
 *
 * Difficulty is per-topic (Laravel never invents a distribution — each topic
 * explicitly carries its own counts). Question type counts remain one global
 * map, keyed by Laravel's own canonical QuestionType values — this is also
 * the AI Question Bank's own documented `question_type_counts` contract (see
 * AI/QB/app/api/question_bank.py's `DirectGenerationRequest.question_type_counts`
 * example and AI/QB/tests/test_canonical_types_contract.py's
 * test_direct_generation_all_7_canonical_types_contract(), which sends these
 * exact 7 keys and asserts the response is subtyped accordingly). The AI
 * service — not Laravel — still owns how those types are placed across
 * modules (same as the assessment-driven path); Laravel only forwards the
 * per-type counts through unchanged (QuestionBankGenerationRequestBuilder).
 *
 * (Authorization is enforced by the controller's Gate::authorize('create',
 * Question::class) + QuestionBankUserSync; this request only validates shape.)
 */
class DirectGenerateQuestionsRequest extends FormRequest
{
    public const DIFFICULTIES = ['easy', 'medium', 'hard'];

    public function authorize(): bool
    {
        return true;
    }

    /** All 7 canonical Laravel question types — the exact keys AI's `question_type_counts` accepts. */
    public static function types(): array
    {
        return QuestionType::values();
    }

    public function rules(): array
    {
        $typeRules = [];
        foreach (self::types() as $type) {
            $typeRules["types.{$type}"] = ['required', 'integer', 'min:0', 'max:100'];
        }

        return [
            'academic_context' => ['required', 'array'],
            'academic_context.topics' => ['required', 'array', 'min:1'],
            'academic_context.topics.*.topic_id' => ['required', 'uuid', 'distinct', 'exists:topics,id'],
            'academic_context.topics.*.session_ids' => ['nullable', 'array'],
            'academic_context.topics.*.session_ids.*' => ['string', 'max:64'],
            'academic_context.topics.*.difficulty' => ['required', 'array'],
            'academic_context.topics.*.difficulty.easy' => ['required', 'integer', 'min:0', 'max:100'],
            'academic_context.topics.*.difficulty.medium' => ['required', 'integer', 'min:0', 'max:100'],
            'academic_context.topics.*.difficulty.hard' => ['required', 'integer', 'min:0', 'max:100'],

            'total_questions' => ['required', 'integer', 'min:1', 'max:100'],

            'types' => ['required', 'array'],
            ...$typeRules,
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $total = (int) $this->input('total_questions');
                $topics = (array) $this->input('academic_context.topics', []);
                $types = (array) $this->input('types', []);

                $extraTypes = array_diff(array_keys($types), self::types());
                if ($extraTypes !== []) {
                    $validator->errors()->add(
                        'types',
                        'Unsupported question types: '.implode(', ', $extraTypes).'.'
                    );
                }

                $difficultySum = 0;
                foreach ($topics as $index => $topic) {
                    $difficulty = is_array($topic) ? (array) ($topic['difficulty'] ?? []) : [];
                    $subtotal = (int) ($difficulty['easy'] ?? 0) + (int) ($difficulty['medium'] ?? 0) + (int) ($difficulty['hard'] ?? 0);
                    if ($subtotal < 1) {
                        $validator->errors()->add(
                            "academic_context.topics.{$index}.difficulty",
                            'Each selected topic must contribute at least one question.'
                        );
                    }
                    $difficultySum += $subtotal;
                }

                if ($difficultySum !== $total) {
                    $validator->errors()->add(
                        'academic_context.topics',
                        "Difficulty counts across all selected topics must sum to total_questions ({$total}); got {$difficultySum}."
                    );
                }

                $typeSum = array_sum(array_map('intval', array_intersect_key($types, array_flip(self::types()))));
                if ($typeSum !== $total) {
                    $validator->errors()->add('types', "Question type counts must sum to total_questions ({$total}); got {$typeSum}.");
                }

                $this->validateTopicSessions($validator, $topics);
            },
        ];
    }

    /**
     * Phase QB-UX-3, Part D: for every topic independently, any non-empty
     * session_ids must belong to that topic's resolved AI module — never a
     * session from a different topic's module. Reuses the existing
     * QuestionBankTargetResolver (no new topic/module mapping table) and
     * mirrors SaveBlueprintRequest::validateSessionIds()'s established
     * per-row membership-check pattern, applied to the nested topics shape.
     *
     * Empty/null session_ids is preserved as "every session in the module" —
     * unchanged semantics, never triggers module resolution at all.
     */
    private function validateTopicSessions(Validator $validator, array $topics): void
    {
        if ($topics === []) {
            return;
        }

        $topicIds = collect($topics)
            ->pluck('topic_id')
            ->filter(fn ($id) => is_string($id) && $id !== '')
            ->unique()
            ->values();

        if ($topicIds->isEmpty()) {
            return;
        }

        $topicModels = Topic::query()->whereIn('id', $topicIds->all())->get()->keyBy('id');
        $resolver = app(QuestionBankTargetResolver::class);

        foreach ($topics as $index => $row) {
            if (! is_array($row)) {
                continue;
            }

            $sessionIds = $row['session_ids'] ?? null;
            if (! is_array($sessionIds) || $sessionIds === []) {
                continue;
            }

            $topicId = $row['topic_id'] ?? null;
            $topic = is_string($topicId) ? $topicModels->get($topicId) : null;
            if (! $topic) {
                // topic_id itself already failed exists:topics,id — don't pile on.
                continue;
            }

            try {
                // Empty requested-session list only resolves diploma + module.
                $target = $resolver->forTopic($topic, []);
            } catch (QuestionBankTargetException) {
                $validator->errors()->add(
                    "academic_context.topics.{$index}.session_ids",
                    "This topic cannot be safely mapped to a single academic module, so its sessions cannot be validated."
                );
                continue;
            }

            $validSessionIds = DB::table('sessions_chatbot')
                ->where('diploma_id', $target->diplomaId)
                ->where('module_id', (int) $target->moduleId)
                ->pluck('session_id')
                ->map(fn ($id) => (string) $id)
                ->all();

            foreach ($sessionIds as $position => $sessionId) {
                if (! is_string($sessionId) || ! in_array($sessionId, $validSessionIds, true)) {
                    $validator->errors()->add(
                        "academic_context.topics.{$index}.session_ids.{$position}",
                        'This session does not belong to the selected topic\'s module.'
                    );
                }
            }
        }
    }
}
