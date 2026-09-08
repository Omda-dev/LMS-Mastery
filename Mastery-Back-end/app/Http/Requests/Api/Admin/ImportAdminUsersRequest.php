<?php

namespace App\Http\Requests\Api\Admin;

use Illuminate\Foundation\Http\FormRequest;

class ImportAdminUsersRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return (bool) ($user?->can('user.import') || $user?->can('users.create'));
    }

    public function rules(): array
    {
        return [
            'file' => ['nullable', 'file', 'max:2048'],
            'csv' => ['nullable', 'file', 'max:2048'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            $upload = $this->file('file') ?? $this->file('csv');
            if ($upload === null) {
                $validator->errors()->add('file', 'A CSV file is required.');

                return;
            }

            $extension = strtolower((string) $upload->getClientOriginalExtension());
            if (! in_array($extension, ['csv', 'txt'], true)) {
                $validator->errors()->add('file', 'Only .csv files are accepted.');
            }
        });
    }

    public function uploadedCsv()
    {
        return $this->file('file') ?? $this->file('csv');
    }
}
