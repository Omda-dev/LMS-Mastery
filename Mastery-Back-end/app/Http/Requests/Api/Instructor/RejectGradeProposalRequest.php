<?php

namespace App\Http\Requests\Api\Instructor;

use Illuminate\Foundation\Http\FormRequest;

class RejectGradeProposalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'manual_marks' => ['nullable', 'numeric', 'min:0'],
        ];
    }
}
