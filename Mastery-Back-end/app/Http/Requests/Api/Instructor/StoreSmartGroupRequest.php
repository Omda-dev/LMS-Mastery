<?php

namespace App\Http\Requests\Api\Instructor;

use App\Enums\SmartGroupLogicalOperatorEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSmartGroupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('operator') && is_string($this->operator)) {
            $this->merge(['operator' => strtoupper($this->operator)]);
        }
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'purpose' => ['nullable', 'string', 'max:1000'],
            'topic_id' => ['nullable', 'uuid', 'exists:topics,id'],
            // Manual path: at least two students picked up front.
            'students' => ['required_without:conditions', 'array', 'min:2'],
            'students.*' => ['uuid', 'exists:students,id'],
            // Rule is optional and not exposed to instructors; when present it must be well-formed.
            'operator' => ['required_with:conditions', 'string', Rule::in(SmartGroupLogicalOperatorEnum::values())],
            'conditions' => ['sometimes', 'array', 'min:1'],
            'conditions.*.field' => ['required_with:conditions', 'string', Rule::in(\App\Enums\SmartGroupConditionFieldEnum::values())],
            'conditions.*.operator' => ['required_with:conditions', 'string'],
            'conditions.*.value' => ['nullable'],
            'conditions.*.topic_id' => ['nullable', 'string'],
            'session_ids' => ['sometimes', 'nullable', 'array'],
            'session_ids.*' => ['string'],
        ];
    }
}
