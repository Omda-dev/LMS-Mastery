<?php

namespace App\Http\Requests\Api\Student;

use Illuminate\Foundation\Http\FormRequest;

class UpdateStudyAvailabilityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'available_minutes_per_day' => ['sometimes', 'required', 'integer', 'min:0', 'max:720'],
            'available_minutes' => ['sometimes', 'required', 'integer', 'min:0', 'max:720'],
            'available_study_days' => ['sometimes', 'nullable', 'array'],
            'available_study_days.*' => ['string'],
        ];
    }
}
