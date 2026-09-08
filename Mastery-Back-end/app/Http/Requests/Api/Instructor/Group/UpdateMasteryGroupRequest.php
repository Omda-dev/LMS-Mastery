<?php

namespace App\Http\Requests\Api\Instructor\Group;

use App\Enums\GroupStatus;
use App\Enums\GroupType;
use App\Enums\SmartGroupConditionFieldEnum;
use App\Enums\SmartGroupConditionOperatorEnum;
use App\Enums\SmartGroupLogicalOperatorEnum;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateMasteryGroupRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'type' => ['sometimes', Rule::enum(GroupType::class)],
            'purpose' => ['sometimes', 'nullable', 'string'],
            'status' => ['sometimes', Rule::enum(GroupStatus::class)],
            'rule_definition' => ['sometimes', 'array'],
            'rule_definition.operator' => ['required_with:rule_definition', Rule::in(SmartGroupLogicalOperatorEnum::values())],
            'rule_definition.conditions' => ['required_with:rule_definition', 'array', 'min:1'],
            'rule_definition.conditions.*.field' => ['required_with:rule_definition', Rule::in(SmartGroupConditionFieldEnum::values())],
            'rule_definition.conditions.*.operator' => ['required_with:rule_definition', Rule::in(SmartGroupConditionOperatorEnum::values())],
            'rule_definition.conditions.*.value' => ['required_with:rule_definition'],
        ];
    }
}
