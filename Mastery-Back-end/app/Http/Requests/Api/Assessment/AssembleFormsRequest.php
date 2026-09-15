<?php

namespace App\Http\Requests\Api\Assessment;

use App\Models\Assessment;
use Illuminate\Foundation\Http\FormRequest;

class AssembleFormsRequest extends FormRequest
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
            // Group-specific exam versions redesign: form_count is now
            // server-derived from assigned group count
            // (AssessmentAssemblyController::assemble() always overrides
            // this) — accepted only for backward compatibility with older
            // clients that still send it.
            'form_count' => ['sometimes', 'integer', 'min:1', 'max:10'],
            // Phase S-1: seed is backend-owned. An explicit value is still
            // accepted (backward compatibility), but the normal Academic
            // request no longer needs to supply one — AssemblySeedResolver
            // fills it in before DeterministicAssemblyService::assemble() runs.
            'seed' => ['nullable', 'integer', 'min:1'],
            'audience_key' => ['required', 'string', 'max:255'],
            'randomize_item_order' => ['sometimes', 'boolean'],
            'randomize_option_order' => ['sometimes', 'boolean'],
        ];
    }
}
