<?php

namespace App\Http\Requests\Api\Admin;

use App\Enums\RoleEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreAdminUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('users.create') ?? false;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:3', 'max:255'],
            'email' => ['required', 'email', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'max:15', 'confirmed'],
            'role' => ['required', 'string', Rule::in($this->assignableRoles())],
            'country_code' => ['sometimes', 'nullable', 'string'],
            'phone_number' => ['sometimes', 'nullable', 'numeric', 'digits_between:7,15'],
            'status' => ['sometimes', Rule::in(['active', 'inactive'])],
        ];
    }

    /**
     * @return list<string>
     */
    private function assignableRoles(): array
    {
        return [
            RoleEnum::INSTRUCTOR->value,
            RoleEnum::CONTENT_REVIEWER->value,
            RoleEnum::ACADEMIC_ADMINISTRATOR->value,
            RoleEnum::SYSTEM_ADMINISTRATOR->value,
        ];
    }
}
