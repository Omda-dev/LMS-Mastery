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
            'password' => ['nullable', 'string', 'max:15'],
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
            if (! in_array($extension, ['csv', 'xlsx'], true)) {
                $validator->errors()->add('file', 'Only .csv and .xlsx files are accepted.');

                return;
            }

            if ($upload->getSize() <= 0) {
                $validator->errors()->add('file', 'The import file is empty.');

                return;
            }

            $mime = strtolower((string) ($upload->getMimeType() ?: $upload->getClientMimeType()));
            $sample = (string) file_get_contents($upload->getRealPath(), false, null, 0, 8);

            if ($extension === 'xlsx') {
                $allowedMimes = [
                    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    'application/zip',
                    'application/octet-stream',
                    'application/vnd.ms-excel',
                ];
                if ($mime !== '' && ! in_array($mime, $allowedMimes, true)) {
                    $validator->errors()->add('file', 'Only CSV and Excel (.xlsx) files are accepted.');

                    return;
                }
                if (! str_starts_with($sample, 'PK')) {
                    $validator->errors()->add('file', 'Only CSV and Excel (.xlsx) files are accepted.');
                }

                return;
            }

            $allowedMimes = [
                'text/csv',
                'text/plain',
                'application/csv',
                'text/x-csv',
                'application/vnd.ms-excel',
                'application/octet-stream',
            ];
            if ($mime !== '' && ! in_array($mime, $allowedMimes, true)) {
                $validator->errors()->add('file', 'Only CSV and Excel (.xlsx) files are accepted.');

                return;
            }

            $body = (string) file_get_contents($upload->getRealPath(), false, null, 0, 2048);
            if ($body === '' || str_starts_with($body, 'PK') || str_contains($body, "\0")) {
                $validator->errors()->add('file', 'Only CSV and Excel (.xlsx) files are accepted.');
            }
        });
    }

    public function uploadedCsv()
    {
        return $this->file('file') ?? $this->file('csv');
    }
}
