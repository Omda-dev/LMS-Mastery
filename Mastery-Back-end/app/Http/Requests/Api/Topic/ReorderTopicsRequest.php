<?php

namespace App\Http\Requests\Api\Topic;

use App\Models\Topic;
use Illuminate\Foundation\Http\FormRequest;

class ReorderTopicsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('reorder', Topic::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'diploma_node_id' => ['required', 'uuid', 'exists:academic_nodes,id'],
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.id' => ['required', 'uuid', 'distinct', 'exists:topics,id'],
            'items.*.display_order' => ['required', 'integer', 'min:0'],
        ];
    }
}
