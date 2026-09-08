<?php

namespace App\Http\Requests\Api\Instructor;

use Illuminate\Foundation\Http\FormRequest;

class GradeSubmissionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'grade' => ['required', 'numeric', 'min:0', 'max:100'],
            'feedback' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ];
    }
}
