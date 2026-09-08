<?php

namespace App\Http\Requests\Api\Student;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreAttemptAnswerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'form_item_id' => ['nullable', 'uuid'],
            'assessment_form_question_id' => ['nullable', 'uuid'],
            'answer' => ['required'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if (! $this->filled('form_item_id') && ! $this->filled('assessment_form_question_id')) {
                $validator->errors()->add(
                    'assessment_form_question_id',
                    'A form item or assembled question is required.'
                );
            }

            $answer = $this->input('answer');

            if (! is_string($answer) && ! is_array($answer)) {
                $validator->errors()->add('answer', 'The answer must be a string or an array.');
            }
        });
    }
}
