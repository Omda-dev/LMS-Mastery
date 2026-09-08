<?php

namespace App\Http\Requests\Api\Instructor;

use Illuminate\Foundation\Http\FormRequest;

class AdjustGradeProposalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'final_marks' => ['required', 'numeric', 'min:0'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ];
    }
}
