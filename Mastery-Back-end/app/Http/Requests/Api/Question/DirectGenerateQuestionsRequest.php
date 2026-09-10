<?php

namespace App\Http\Requests\Api\Question;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Body for POST /api/questions/generate (direct Question Bank generation).
 *
 * Frontend vocabulary only — no AI terms ("normal") are accepted or returned.
 *
 * {
 *   "academic_context": { "topic_id": "<uuid>", "session_ids": ["1_0","1_1"] },
 *   "total_questions": 10,
 *   "difficulty": { "easy": 3, "medium": 5, "hard": 2 },
 *   "types":      { "mcq": 6, "true_false": 2, "essay": 2 }
 * }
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
            'academic_context.topic_id' => ['required', 'uuid', 'exists:topics,id'],
            'academic_context.session_ids' => ['nullable', 'array'],
            'academic_context.session_ids.*' => ['string', 'max:64'],

            'total_questions' => ['required', 'integer', 'min:1', 'max:100'],

            'difficulty' => ['required', 'array'],
            'difficulty.easy' => ['required', 'integer', 'min:0', 'max:100'],
            'difficulty.medium' => ['required', 'integer', 'min:0', 'max:100'],
            'difficulty.hard' => ['required', 'integer', 'min:0', 'max:100'],

            'types' => ['required', 'array'],
            'types.mcq' => ['required', 'integer', 'min:0', 'max:100'],
            'types.true_false' => ['required', 'integer', 'min:0', 'max:100'],
            'types.essay' => ['required', 'integer', 'min:0', 'max:100'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $total = (int) $this->input('total_questions');

            $difficulty = (array) $this->input('difficulty', []);
            $types = (array) $this->input('types', []);

            $extraDifficulty = array_diff(array_keys($difficulty), self::DIFFICULTIES);
            if ($extraDifficulty !== []) {
                $validator->errors()->add('difficulty', 'Unknown difficulty keys: '.implode(', ', $extraDifficulty).'.');
            }

            $extraTypes = array_diff(array_keys($types), self::TYPES);
            if ($extraTypes !== []) {
                $validator->errors()->add(
                    'types',
                    'Unsupported question types: '.implode(', ', $extraTypes).'. Coding is not available in this version.'
                );
            }

            $difficultySum = array_sum(array_map('intval', array_intersect_key($difficulty, array_flip(self::DIFFICULTIES))));
            if ($difficultySum !== $total) {
                $validator->errors()->add('difficulty', "Difficulty counts must sum to total_questions ({$total}); got {$difficultySum}.");
            }

            $typeSum = array_sum(array_map('intval', array_intersect_key($types, array_flip(self::TYPES))));
            if ($typeSum !== $total) {
                $validator->errors()->add('types', "Question type counts must sum to total_questions ({$total}); got {$typeSum}.");
            }
        }];
    }
}
