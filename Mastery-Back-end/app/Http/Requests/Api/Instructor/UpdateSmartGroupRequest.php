<?php

namespace App\Http\Requests\Api\Instructor;

use Illuminate\Foundation\Http\FormRequest;

class UpdateSmartGroupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'purpose' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'topic_id' => ['sometimes', 'nullable', 'uuid', 'exists:topics,id'],
            'session_ids' => ['sometimes', 'nullable', 'array'],
            'session_ids.*' => ['string'],
        ];
    }
}
