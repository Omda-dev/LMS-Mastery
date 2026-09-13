<?php

namespace App\Http\Requests\Auth;

use App\Enums\RoleEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'email' => $this->string('email')->lower()->trim()->value(),
            'name' => $this->string('name')->trim()->value(),
            'country_code' => $this->filled('country_code')
                ? trim((string) $this->input('country_code'))
                : $this->input('country_code'),
            'phone_number' => $this->filled('phone_number')
                ? preg_replace('/\s+/', '', (string) $this->input('phone_number'))
                : $this->input('phone_number'),
        ]);
    }

    public function rules(): array
    {
        return [
            'name' => [
                'required',
                'string',
                'min:3',
                'max:25',
                'regex:/^[A-Z][a-zA-Z\s]*$/',
            ],
            'email' => [
                'required',
                'email',
                'unique:users,email',
                'regex:/^[A-Za-z0-9._%+-]{1,30}@(icloud\.com|yahoo\.com|gmail\.com)$/',
            ],
            'password' => [
                'required',
                'string',
                'min:8',
                'max:15',
                'confirmed',
                'regex:/^[\x20-\x7E]+$/',
                'regex:/[a-z]/',
                'regex:/[A-Z]/',
                'regex:/[0-9]/',
                'regex:/[@$!%*?&#]/',
            ],
            'phone_number' => ['required', 'numeric', 'digits_between:7,15'],
            'country_code' => ['required', 'string'],
            'role' => [
                'sometimes',
                'nullable',
                'string',
                Rule::in(RoleEnum::values()),
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'Name is required.',
            'name.regex' => 'The name must start with a capital letter and contain English letters and spaces only.',
            'email.required' => 'Email is required.',
            'email.email' => 'Enter a valid email address.',
            'email.regex' => 'Use an English email ending with @icloud.com, @yahoo.com, or @gmail.com.',
            'email.unique' => 'This email is already registered.',
            'password.required' => 'Password is required.',
            'password.min' => 'The password must be between 8 and 15 characters.',
            'password.max' => 'The password must be between 8 and 15 characters.',
            'password.regex' => 'The password must include uppercase, lowercase, a number, and a special character (@$!%*?&#).',
            'password.confirmed' => 'Password confirmation does not match.',
            'phone_number.required' => 'Phone number is required.',
            'phone_number.numeric' => 'The phone number must contain digits only.',
            'phone_number.digits_between' => 'The phone number must contain 7 to 15 digits only.',
            'country_code.required' => 'Country code is required.',
        ];
    }
}
