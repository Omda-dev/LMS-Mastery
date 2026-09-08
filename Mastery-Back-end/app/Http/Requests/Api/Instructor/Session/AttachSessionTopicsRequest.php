<?php

namespace App\Http\Requests\Api\Instructor\Session;

use Illuminate\Foundation\Http\FormRequest;

class AttachSessionTopicsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'topics' => [
                'required',
                'array',
                'min:1',
            ],

            'topics.*.topic_id' => [
                'required',
                'uuid',
                'distinct',
                'exists:topics,id',
            ],

            'topics.*.weight' => [
                'nullable',
                'numeric',
                'min:0',
            ],
        ];
    }
}
