<?php

namespace App\Http\Requests\Api\Topic;

use App\Models\Topic;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTopicRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Topic::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('name')) {
            $this->merge(['name' => trim((string) $this->input('name'))]);
        }
    }

    public function rules(): array
    {
        return [
            'diploma_node_id' => ['required', 'uuid', 'exists:academic_nodes,id'],
            'kind' => ['required', Rule::in([Topic::KIND_GROUP, Topic::KIND_TOPIC])],
            'parent_topic_id' => [
                Rule::requiredIf(fn () => $this->input('kind') === Topic::KIND_TOPIC),
                Rule::prohibitedIf(fn () => $this->input('kind') === Topic::KIND_GROUP),
                'nullable',
                'uuid',
                'exists:topics,id',
            ],
            'name' => ['required', 'string', 'max:120'],
            'display_order' => ['sometimes', 'integer', 'min:0'],
            'academic_group_id' => [
                'sometimes',
                'nullable',
                'uuid',
                'exists:groups,id',
            ],
            'course_node_id' => ['sometimes', 'nullable', 'uuid', 'exists:academic_nodes,id'],
            'session_node_id' => ['sometimes', 'nullable', 'uuid', 'exists:academic_nodes,id'],
        ];
    }
}
