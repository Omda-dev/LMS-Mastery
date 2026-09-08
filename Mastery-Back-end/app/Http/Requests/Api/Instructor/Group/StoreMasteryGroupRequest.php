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

class StoreMasteryGroupRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::enum(GroupType::class)],
            'purpose' => ['nullable', 'string'],
            'status' => ['nullable', Rule::enum(GroupStatus::class)],
            'rule_definition' => ['required', 'array'],
            'rule_definition.operator' => ['required', Rule::in(SmartGroupLogicalOperatorEnum::values())],
            'rule_definition.conditions' => ['required', 'array', 'min:1'],
            'rule_definition.conditions.*.field' => ['required', Rule::in(SmartGroupConditionFieldEnum::values())],
            'rule_definition.conditions.*.operator' => ['required', Rule::in(SmartGroupConditionOperatorEnum::values())],
            'rule_definition.conditions.*.value' => ['required'],
            'rule_definition.conditions.*.topic_id' => ['required_if:rule_definition.conditions.*.field,topic_mastery,mastery_band,last_activity_at,last_score', 'uuid'],
        ];
    }
}
