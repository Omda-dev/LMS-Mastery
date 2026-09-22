<?php

namespace App\Http\Requests\Api\Question;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Body for POST /api/questions/bulk-retire.
 *
 * { "question_ids": ["uuid-1", "uuid-2"] }
 *
 * Duplicate ids are rejected explicitly (422), never silently deduplicated —
 * consistent with this phase's "no silent partial success / no silent magic"
 * rule for bulk actions.
 *
 * Authorization (QuestionPolicy::retireAny) is enforced by the controller,
 * matching every other Question request class in this project.
 */
class BulkRetireQuestionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'question_ids' => ['required', 'array', 'min:1'],
            'question_ids.*' => ['required', 'uuid', 'distinct', 'exists:question_bank,id'],
        ];
    }
}
