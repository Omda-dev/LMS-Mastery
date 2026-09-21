<?php

namespace App\Http\Requests\Api\Instructor;

use Illuminate\Foundation\Http\FormRequest;

class GenerateAiSmartGroupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'topic_id' => ['required', 'uuid', 'exists:topics,id'],
            'name' => ['nullable', 'string', 'max:255'],
            'purpose' => ['nullable', 'string', 'max:1000'],
            'group_aim' => ['nullable', 'string', 'max:1000'],
            'assessment_type' => ['nullable', 'string', 'in:Exam,Quiz,Practice'],
            'exam_id' => ['nullable', 'string'],
            'module_id' => ['nullable', 'string'],
            'session_ids' => ['nullable', 'array'],
            'session_ids.*' => ['string'],
        ];
    }
}
