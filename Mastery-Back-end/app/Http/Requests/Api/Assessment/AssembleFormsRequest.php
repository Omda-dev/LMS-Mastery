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
            'form_count' => ['required', 'integer', 'min:1', 'max:10'],
            'seed' => ['required', 'integer', 'min:1'],
            'audience_key' => ['required', 'string', 'max:255'],
            'randomize_item_order' => ['sometimes', 'boolean'],
            'randomize_option_order' => ['sometimes', 'boolean'],
        ];
    }
}
