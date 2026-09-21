<?php

namespace App\Http\Requests\Api\AI;

use Illuminate\Foundation\Http\FormRequest;

class StoreAiDailyPlanRequest extends FormRequest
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
            'student_id' => ['required', 'string'],
            'plan_date' => ['nullable', 'date'],
            'target_date' => ['nullable', 'date'],
            'date' => ['nullable', 'date'],
            'capacity_minutes' => ['nullable', 'integer', 'min:1'],
            'total_allocated_minutes' => ['nullable', 'integer'],
            'planned_minutes' => ['nullable', 'integer'],
            'items' => ['nullable', 'array'],
            'items.*.session_id' => ['nullable'],
            'items.*.module_id' => ['nullable'],
            'items.*.title' => ['nullable', 'string', 'max:255'],
            'items.*.activity_type' => ['nullable', 'string'],
            'items.*.estimated_minutes' => ['nullable', 'integer', 'min:1'],
            'items.*.duration_minutes' => ['nullable', 'integer', 'min:1'],
            'items.*.priority' => ['nullable', 'integer'],
            'items.*.notes' => ['nullable', 'string'],
            'items.*.reason' => ['nullable', 'string'],
            'schedule' => ['nullable', 'array'],
            'schedule.*.day' => ['nullable', 'string'],
            'schedule.*.module_id' => ['nullable'],
            'schedule.*.session_id' => ['nullable'],
            'schedule.*.activity_type' => ['nullable', 'string'],
            'schedule.*.duration_minutes' => ['nullable', 'integer', 'min:1'],
            'schedule.*.priority' => ['nullable', 'integer'],
            'schedule.*.reason' => ['nullable', 'string'],
            'priority_practice_sets' => ['nullable', 'array'],
            'priority_practice_sets.*.priority' => ['nullable', 'integer'],
            'priority_practice_sets.*.practice_title' => ['nullable', 'string'],
            'priority_practice_sets.*.module_id' => ['nullable'],
            'priority_practice_sets.*.session_id' => ['nullable'],
            'priority_practice_sets.*.questions' => ['nullable', 'array'],
            'priority_practice_sets.*.questions.*.id' => ['nullable', 'string'],
            'priority_practice_sets.*.questions.*.ai_question_id' => ['nullable', 'string'],
            'priority_practice_sets.*.questions.*.question_text' => ['required_with:priority_practice_sets.*.questions', 'string'],
            'priority_practice_sets.*.questions.*.type' => ['nullable', 'string'],
            'priority_practice_sets.*.questions.*.question_type' => ['nullable', 'string'],
            'priority_practice_sets.*.questions.*.options' => ['nullable', 'array'],
            'priority_practice_sets.*.questions.*.answer' => ['nullable'],
            'priority_practice_sets.*.questions.*.correct_answer' => ['nullable'],
            'priority_practice_sets.*.questions.*.explanation' => ['nullable', 'string'],
            'reasoning_summary' => ['nullable', 'string'],
            'ai_planning_rationale' => ['nullable', 'string'],
        ];
    }
}
