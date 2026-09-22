<?php

namespace App\Http\Requests\Api\Academic;

use App\Models\AcademicNode;
use App\Models\Group;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreAcademicGroupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Group::class) === true;
    }

    protected function prepareForValidation(): void
    {
        $diplomaId = $this->input('diploma_id') ?? $this->input('diploma_node_id');

        $names = $this->input('names');
        if (is_array($names)) {
            $names = array_values(array_filter(array_map(
                fn ($name) => is_string($name) ? trim($name) : $name,
                $names,
            )));
        }

        $this->merge([
            'name' => is_string($this->input('name')) ? trim($this->input('name')) : $this->input('name'),
            'names' => $names,
            'diploma_id' => $diplomaId,
        ]);
    }

    public function rules(): array
    {
        $englishName = ['string', 'max:25', 'regex:/^(?=.*[A-Za-z])[A-Za-z0-9 _-]+$/'];

        return [
            'name' => array_merge(['required_without:names', 'nullable'], $englishName),
            'names' => ['required_without:name', 'nullable', 'array', 'min:1'],
            'names.*' => array_merge(['required'], $englishName),
            'diploma_id' => ['required', 'uuid', 'exists:academic_nodes,id'],
            'status' => ['sometimes', Rule::in(['start', 'in_progress', 'end', 'planned', 'upcoming', 'active', 'completed', 'cancelled', 'inactive'])],
            'start_date' => ['sometimes', 'nullable', 'date'],
            'end_date' => ['sometimes', 'nullable', 'date', 'after_or_equal:start_date'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.regex' => 'Use English letters and numbers only (spaces, - and _ allowed), and include at least one letter.',
            'names.*.regex' => 'Use English letters and numbers only (spaces, - and _ allowed), and include at least one letter.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $diplomaId = $this->input('diploma_id');
            if (! is_string($diplomaId) || $diplomaId === '') {
                return;
            }

            $isDiploma = AcademicNode::query()
                ->whereKey($diplomaId)
                ->where('level', 'diploma')
                ->exists();

            if (! $isDiploma) {
                $validator->errors()->add('diploma_id', 'The selected diploma is invalid.');

                return;
            }

            $names = collect($this->input('names') ?? [$this->input('name')])
                ->filter(fn ($name) => is_string($name) && trim($name) !== '')
                ->map(fn ($name) => trim($name))
                ->values();

            $keys = $names->map(fn (string $name) => mb_strtolower($name));
            if ($keys->count() !== $keys->unique()->count()) {
                $validator->errors()->add('names', 'Group names must be unique for this diploma.');
            }

            $existing = Group::query()
                ->where('academic_node_id', $diplomaId)
                ->pluck('name')
                ->map(fn ($name) => mb_strtolower((string) $name))
                ->all();

            foreach ($names as $index => $name) {
                if (! in_array(mb_strtolower($name), $existing, true)) {
                    continue;
                }

                $field = is_array($this->input('names')) ? "names.{$index}" : 'name';
                $validator->errors()->add($field, "A group named “{$name}” already exists for this diploma.");
            }
        });
    }
}
