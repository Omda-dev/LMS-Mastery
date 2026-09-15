<?php

namespace App\Http\Requests\Api\Assessment;

use App\Enums\AssessmentType;
use App\Enums\RoleEnum;
use App\Models\AcademicScopeAssignment;
use App\Models\Assessment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreAssessmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $assessment = $this->route('assessment');

        if ($assessment instanceof Assessment) {
            return $this->user()?->can('update', $assessment) === true;
        }

        return $this->user()?->can('create', Assessment::class) === true;
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::in(AssessmentType::values())],
            'form_count' => ['required', 'integer', 'min:1', 'max:10'],
            'randomize_item_order' => ['required', 'boolean'],
            'randomize_option_order' => ['required', 'boolean'],
            'duration_minutes' => ['nullable', 'integer', 'min:1', 'max:1440'],
            'available_from' => ['nullable', 'date'],
            'last_allowed_start' => ['nullable', 'date'],
            // One-attempt-per-student redesign: the frontend no longer shows
            // or sends these — new assessments rely entirely on the
            // `assessments` table's own column defaults (attempt_limit=1,
            // result_selection_rule='highest', migration
            // 2026_08_24_000002_add_blueprints_forms_and_exposure.php).
            // Still validated and honored when an older client (or a
            // legacy/administrative flow) DOES send them, for API backward
            // compatibility — never silently dropped, only no longer required.
            'attempt_limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'result_selection_rule' => ['sometimes', Rule::in(['highest', 'latest', 'first'])],
            'result_release_mode' => ['required', Rule::in(['manual', 'immediate', 'scheduled'])],
            'scheduled_release_at' => ['nullable', 'date', 'after:now', 'required_if:result_release_mode,scheduled'],
            'group_ids' => ['nullable', 'array'],
            'group_ids.*' => ['string', 'exists:groups,id'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            // Phase O-1: either boundary may be null; when both are present,
            // last_allowed_start >= available_from (equal is valid — only a
            // last_allowed_start strictly BEFORE available_from is rejected).
            $availableFrom = null;
            $lastAllowedStart = null;
            try {
                $availableFrom = $this->date('available_from');
            } catch (\Throwable) {
                // Already flagged by the `date` rule above; nothing more to add.
            }
            try {
                $lastAllowedStart = $this->date('last_allowed_start');
            } catch (\Throwable) {
            }
            if ($availableFrom && $lastAllowedStart && $lastAllowedStart->lt($availableFrom)) {
                $validator->errors()->add('last_allowed_start', 'Last allowed start must be at or after Available From.');
            }

            $user = $this->user();
            if ($user && $user->hasRole(RoleEnum::INSTRUCTOR->value) && ! $user->hasRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value)) {
                $groupIds = $this->input('group_ids', []);
                if (! empty($groupIds) && is_array($groupIds)) {
                    $assignedGroupIds = AcademicScopeAssignment::query()
                        ->where('user_id', $user->id)
                        ->whereNotNull('group_id')
                        ->pluck('group_id')
                        ->all();

                    foreach ($groupIds as $groupId) {
                        if (! in_array($groupId, $assignedGroupIds, true)) {
                            $validator->errors()->add('group_ids', 'You can only assign groups assigned to you in your diploma.');
                            break;
                        }
                    }
                }
            }
        }];
    }
}
