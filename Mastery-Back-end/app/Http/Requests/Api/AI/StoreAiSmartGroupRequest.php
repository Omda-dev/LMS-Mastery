<?php

namespace App\Http\Requests\Api\AI;

use App\Enums\SmartGroupLogicalOperatorEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreAiSmartGroupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'purpose' => ['nullable', 'string', 'max:1000'],
            'operator' => ['required', 'string', Rule::in(SmartGroupLogicalOperatorEnum::values())],
            'conditions' => ['required', 'array', 'min:1'],
            'conditions.*.field' => ['required', 'string'],
            'conditions.*.operator' => ['required', 'string'],
            'conditions.*.value' => ['nullable'],
            'conditions.*.topic_id' => ['nullable', 'string'],
            'delivery_scope_id' => ['nullable', 'uuid', 'exists:instructor_scopes,id'],
            'focus_topic_id' => ['nullable', 'uuid', 'exists:topics,id'],
        ];
    }
}
