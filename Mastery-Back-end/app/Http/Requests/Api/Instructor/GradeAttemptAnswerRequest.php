<?php

namespace App\Http\Requests\Api\Instructor;

use Illuminate\Foundation\Http\FormRequest;

class GradeAttemptAnswerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'marks_awarded' => ['required_without:criteria', 'nullable', 'numeric', 'min:0'],
            'feedback' => ['nullable', 'string', 'max:2000'],
            'criteria' => ['nullable', 'array', 'min:1'],
            'criteria.*.rubric_criterion_id' => ['required_with:criteria', 'string'],
            'criteria.*.marks_awarded' => ['required_with:criteria', 'numeric', 'min:0'],
            'criteria.*.comment' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
