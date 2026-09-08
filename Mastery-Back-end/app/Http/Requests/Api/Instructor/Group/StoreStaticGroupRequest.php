<?php

namespace App\Http\Requests\Api\Instructor\Group;

use App\Enums\GroupType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreStaticGroupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => [
                'required',
                'string',
                'max:255',
            ],

            'purpose' => [
                'nullable',
                'string',
                'max:1000',
            ],

            'type' => [
                'sometimes',
                Rule::enum(GroupType::class),
            ],
        ];
    }
}
