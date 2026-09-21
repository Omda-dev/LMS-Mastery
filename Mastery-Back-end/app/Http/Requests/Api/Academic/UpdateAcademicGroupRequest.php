<?php

namespace App\Http\Requests\Api\Academic;

use App\Models\Group;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateAcademicGroupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('group')) === true;
    }

    protected function prepareForValidation(): void
    {
        $name = $this->input('name') ?? $this->input('title');
        $this->merge([
            'name' => is_string($name) ? trim($name) : $name,
        ]);
    }

    public function rules(): array
    {
        return [
            'name' => ['required_without:status', 'nullable', 'string', 'max:25', 'regex:/^(?=.*[A-Za-z])[A-Za-z0-9 _-]+$/'],
            'status' => ['required_without:name', 'nullable', Rule::in(['start', 'in_progress', 'end', 'planned', 'upcoming', 'active', 'completed', 'cancelled', 'inactive'])],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $group = $this->route('group');
            $name = $this->input('name');
            if (! $group instanceof Group || ! is_string($name) || $name === '') {
                return;
            }

            $taken = Group::query()
                ->where('academic_node_id', $group->academic_node_id)
                ->where('id', '!=', $group->id)
                ->get()
                ->contains(fn (Group $item) => mb_strtolower((string) $item->name) === mb_strtolower($name));

            if ($taken) {
                $validator->errors()->add('name', "A group named “{$name}” already exists for this diploma.");
            }
        });
    }

    public function messages(): array
    {
        return [
            'name.regex' => 'Use English letters and numbers only (spaces, - and _ allowed), and include at least one letter.',
        ];
    }
}
