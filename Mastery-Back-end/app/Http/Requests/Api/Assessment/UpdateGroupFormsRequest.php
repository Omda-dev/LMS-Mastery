<?php

namespace App\Http\Requests\Api\Assessment;

use App\Models\Assessment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Body for PUT /api/assessments/{assessment}/group-forms:
 *
 *   { "mappings": [{ "group_id": "...", "assessment_form_id": "..." }, ...] }
 *
 * A full replace of this assessment's Group -> Form assignments — need not
 * be complete (the Academic Admin/Instructor may build it up incrementally
 * before publish; completeness is enforced at publish time instead, see
 * AssessmentManagementController::publish()). What IS enforced here is
 * structural validity: every group/form actually belongs to THIS assessment,
 * and the payload itself never asks for the same group or the same form
 * twice (the one-to-one invariant `assessment_group_forms`'s own unique
 * constraints also enforce at the database level).
 */
class UpdateGroupFormsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $assessment = $this->route('assessment');

        return $assessment instanceof Assessment
            && $this->user()?->can('assemble', $assessment) === true;
    }

    public function rules(): array
    {
        return [
            'mappings' => ['present', 'array'],
            'mappings.*.group_id' => ['required', 'string', 'exists:groups,id'],
            'mappings.*.assessment_form_id' => ['required', 'string', 'exists:assessment_forms,id'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            /** @var Assessment $assessment */
            $assessment = $this->route('assessment');
            $mappings = (array) $this->input('mappings', []);

            $assignedGroupIds = $assessment->groups()->pluck('groups.id')->map(fn ($id) => (string) $id)->all();
            $assessmentFormIds = $assessment->forms()->pluck('assessment_forms.id')->map(fn ($id) => (string) $id)->all();

            $seenGroupIds = [];
            $seenFormIds = [];

            foreach ($mappings as $index => $mapping) {
                $groupId = (string) ($mapping['group_id'] ?? '');
                $formId = (string) ($mapping['assessment_form_id'] ?? '');

                if ($groupId !== '' && ! in_array($groupId, $assignedGroupIds, true)) {
                    $validator->errors()->add("mappings.{$index}.group_id", 'This group is not assigned to this assessment.');
                }
                if ($formId !== '' && ! in_array($formId, $assessmentFormIds, true)) {
                    $validator->errors()->add("mappings.{$index}.assessment_form_id", 'This form does not belong to this assessment.');
                }

                if ($groupId !== '') {
                    if (isset($seenGroupIds[$groupId])) {
                        $validator->errors()->add("mappings.{$index}.group_id", 'Each group can only be mapped to one form.');
                    }
                    $seenGroupIds[$groupId] = true;
                }
                if ($formId !== '') {
                    if (isset($seenFormIds[$formId])) {
                        $validator->errors()->add("mappings.{$index}.assessment_form_id", 'Each form can only be mapped to one group.');
                    }
                    $seenFormIds[$formId] = true;
                }
            }
        }];
    }
}
