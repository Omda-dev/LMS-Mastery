<?php

namespace App\Http\Requests\Api\Instructor;

use Illuminate\Foundation\Http\FormRequest;

class StoreInstructorAssignmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string'],
            'due_at' => ['sometimes', 'nullable', 'date'],
            'status' => ['sometimes', 'in:draft,published'],
            'academic_node_id' => ['sometimes', 'nullable', 'uuid', 'exists:academic_nodes,id'],
            'group_ids' => ['sometimes', 'array'],
            'group_ids.*' => ['uuid', 'exists:groups,id'],
            'student_ids' => ['sometimes', 'array'],
            'student_ids.*' => ['uuid', 'exists:students,id'],
        ];
    }
}
