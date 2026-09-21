<?php

namespace App\Http\Requests\Api\AI;

use Illuminate\Foundation\Http\FormRequest;

class StoreAiPracticeExamRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'assessment_type' => ['nullable', 'string'],
            'exam_id' => ['nullable', 'string'],
            'practice_exam_id' => ['nullable', 'string'],
            'assignment_id' => ['nullable', 'string'],
            'source_assessment_id' => ['nullable', 'string'],
            'group_id' => ['nullable', 'uuid', 'exists:mastery_groups,id'],
            'module_ids' => ['nullable', 'array'],
            'module_ids.*' => ['nullable'],
            'session_ids' => ['nullable', 'array'],
            'session_ids.*' => ['nullable'],
            'group_aim' => ['nullable', 'string', 'max:1000'],
            'title' => ['nullable', 'string', 'max:255'],
            'questions' => ['required', 'array', 'min:1'],
            'questions.*.id' => ['nullable', 'string'],
            'questions.*.ai_question_id' => ['nullable', 'string'],
            'questions.*.question_text' => ['required', 'string'],
            'questions.*.type' => ['nullable', 'string'],
            'questions.*.question_type' => ['nullable', 'string'],
            'questions.*.difficulty' => ['nullable', 'string'],
            'questions.*.mark' => ['nullable', 'numeric'],
            'questions.*.options' => ['nullable', 'array'],
            'questions.*.answer' => ['nullable'],
            'questions.*.correct_answer' => ['nullable'],
            'questions.*.explanation' => ['nullable', 'string'],
            'questions.*.module_id' => ['nullable'],
            'questions.*.topic_id' => ['nullable'],
            'questions.*.session_id' => ['nullable'],
            'questions.*.target_module_id' => ['nullable'],
            'questions.*.target_session_id' => ['nullable'],
            'questions.*.starter_code' => ['nullable', 'string'],
            'questions.*.coding_config' => ['nullable', 'array'],
        ];
    }
}
