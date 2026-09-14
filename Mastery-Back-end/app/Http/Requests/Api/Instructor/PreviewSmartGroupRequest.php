<?php

namespace App\Http\Requests\Api\Instructor;

use App\Enums\SmartGroupLogicalOperatorEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PreviewSmartGroupRequest extends FormRequest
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
            'group_id' => ['nullable', 'string', 'exists:mastery_groups,id'],
            'operator' => ['required_without:group_id', 'string', Rule::in(SmartGroupLogicalOperatorEnum::values())],
            'conditions' => ['required_without:group_id', 'array', 'min:1'],
            'conditions.*.field' => ['required_with:conditions', 'string', Rule::in(\App\Enums\SmartGroupConditionFieldEnum::values())],
            'conditions.*.operator' => ['required_with:conditions', 'string'],
            'conditions.*.value' => ['nullable'],
            'conditions.*.topic_id' => ['nullable', 'string'],
        ];
    }
}
