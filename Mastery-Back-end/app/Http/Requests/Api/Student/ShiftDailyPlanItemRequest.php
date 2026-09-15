<?php

namespace App\Http\Requests\Api\Student;

use Illuminate\Foundation\Http\FormRequest;

class ShiftDailyPlanItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'target_date' => ['sometimes', 'required', 'date'],
            'scheduled_date' => ['sometimes', 'required', 'date'],
            'shifted_to_date' => ['sometimes', 'required', 'date'],
        ];
    }
}
