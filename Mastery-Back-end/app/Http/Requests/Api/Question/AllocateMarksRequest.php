<?php

namespace App\Http\Requests\Api\Question;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Body for POST /api/questions/allocate-marks.
 *
 * Frontend vocabulary only — Laravel's own easy/medium/hard, never AI's
 * easy/normal/hard (AllocateMarksController translates before calling
 * QuestionBankClient::allocateMarks(), the same convention
 * QuestionBankGenerationRequestBuilder already uses for generation).
 *
 * {
 *   "total_marks": 40,
 *   "difficulty_counts": { "easy": 3, "medium": 5, "hard": 2 }
 * }
 *
 * These guardrails mirror the AI service's own request-shape checks
 * (AI/QB app/api/question_bank.py's allocate_marks_endpoint()) so a plainly
 * invalid request fails fast with a normal 422 instead of a round trip to
 * the AI service — they do NOT reimplement the allocation algorithm itself
 * (allocate_integer_marks() stays exclusively AI-side).
 */
class AllocateMarksRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'total_marks' => ['required', 'integer', 'min:1'],
            'difficulty_counts' => ['required', 'array'],
            'difficulty_counts.easy' => ['nullable', 'integer', 'min:0'],
            'difficulty_counts.medium' => ['nullable', 'integer', 'min:0'],
            'difficulty_counts.hard' => ['nullable', 'integer', 'min:0'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $counts = (array) $this->input('difficulty_counts', []);
            $totalQuestions = (int) ($counts['easy'] ?? 0) + (int) ($counts['medium'] ?? 0) + (int) ($counts['hard'] ?? 0);

            if ($totalQuestions < 1) {
                $validator->errors()->add('difficulty_counts', 'Sum of difficulty counts must be at least 1 question.');

                return;
            }

            $totalMarks = (int) $this->input('total_marks');
            if ($totalMarks < $totalQuestions) {
                $validator->errors()->add(
                    'total_marks',
                    "Total marks ({$totalMarks}) cannot be less than the total number of questions ({$totalQuestions}). Each question requires at least 1 mark."
                );
            }
        }];
    }
}
