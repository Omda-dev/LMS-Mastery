<?php

namespace App\Http\Requests\Api\Admin;

use App\Enums\RoleEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateUserRoleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('users.update') ?? false;
    }

    public function rules(): array
    {
        $roles = RoleEnum::values();
        if (! $this->user()?->hasRole(RoleEnum::SYSTEM_ADMINISTRATOR->value)) {
            $roles = array_values(array_filter(
                $roles,
                fn (string $role) => $role !== RoleEnum::SYSTEM_ADMINISTRATOR->value
            ));
        }

        return [
            'role' => ['required', 'string', Rule::in($roles)],
        ];
    }
}
