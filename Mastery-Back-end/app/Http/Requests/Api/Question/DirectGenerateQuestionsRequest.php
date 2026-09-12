<?php

namespace App\Http\Requests\Api\Question;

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
 *   "types": { "mcq": 6, "true_false": 2, "essay": 2 }
 * }
 *
 * Difficulty is per-topic (Laravel never invents a distribution — each topic
 * explicitly carries its own counts). Question type counts remain one global
 * map: the AI service, not Laravel, owns how those types are placed across
 * modules (same as the assessment-driven path).
 *
 * (Authorization is enforced by the controller's Gate::authorize('create',
 * Question::class) + QuestionBankUserSync; this request only validates shape.)
 */
class DirectGenerateQuestionsRequest extends FormRequest
{
    public const DIFFICULTIES = ['easy', 'medium', 'hard'];

    public const TYPES = ['mcq', 'true_false', 'essay'];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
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
            'types.mcq' => ['required', 'integer', 'min:0', 'max:100'],
            'types.true_false' => ['required', 'integer', 'min:0', 'max:100'],
            'types.essay' => ['required', 'integer', 'min:0', 'max:100'],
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

                $extraTypes = array_diff(array_keys($types), self::TYPES);
                if ($extraTypes !== []) {
                    $validator->errors()->add(
                        'types',
                        'Unsupported question types: '.implode(', ', $extraTypes).'. Coding is not available in this version.'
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

                $typeSum = array_sum(array_map('intval', array_intersect_key($types, array_flip(self::TYPES))));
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
