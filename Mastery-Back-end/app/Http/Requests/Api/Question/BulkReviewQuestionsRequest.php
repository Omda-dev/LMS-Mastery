<?php

namespace App\Http\Requests\Api\Question;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Body for POST /api/question-reviews/bulk-decide.
 *
 * { "question_ids": ["uuid-1", "uuid-2"], "decision": "approve"|"reject", "reason": "..." }
 *
 * One shared decision + reason applies to the whole batch — the single-item
 * flow (ReviewQuestionRequest) already requires a reason only for reject,
 * mirrored here exactly. Duplicate ids are rejected explicitly (422), never
 * silently deduplicated, matching BulkRetireQuestionsRequest's convention.
 *
 * Unlike bulk-retire (which is all-or-nothing), a question that is no
 * longer in_review at the moment the transaction locks it is not a request
 * error — the controller reports it as `skipped`, never mutates it, and
 * still processes every other valid id in the batch.
 */
class BulkReviewQuestionsRequest extends FormRequest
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
            'decision' => ['required', Rule::in(['approve', 'reject'])],
            'reason' => ['nullable', 'string', 'max:100', 'required_if:decision,reject'],
        ];
    }
}
