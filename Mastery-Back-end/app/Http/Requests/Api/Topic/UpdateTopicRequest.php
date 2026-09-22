<?php

namespace App\Http\Requests\Api\Topic;

use App\Models\Topic;
use Illuminate\Foundation\Http\FormRequest;

class UpdateTopicRequest extends FormRequest
{
    public function authorize(): bool
    {
        $topic = $this->route('topic');

        return $topic instanceof Topic
            && ($this->user()?->can('update', $topic) ?? false);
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
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'parent_topic_id' => ['sometimes', 'required', 'uuid', 'exists:topics,id'],
            'display_order' => ['sometimes', 'integer', 'min:0'],
            'academic_group_id' => [
                'sometimes',
                'nullable',
                'uuid',
                'exists:groups,id',
            ],
            'course_node_id' => ['sometimes', 'nullable', 'uuid', 'exists:academic_nodes,id'],
            'session_node_id' => ['sometimes', 'nullable', 'uuid', 'exists:academic_nodes,id'],
            'diploma_node_id' => ['prohibited'],
            'kind' => ['prohibited'],
            'status' => ['prohibited'],
            'retired_at' => ['prohibited'],
            'retired_by' => ['prohibited'],
        ];
    }
}
