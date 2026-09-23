<?php

namespace App\Http\Requests\Api\Student;

use Illuminate\Foundation\Http\FormRequest;

class StoreSubmissionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'content' => ['required', 'string'],
            'attachment_url' => ['sometimes', 'nullable', 'url', 'max:2048'],
            'sql_content' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'report' => ['sometimes', 'nullable', 'file', 'max:51200', 'extensions:pdf,doc,docx'],
        ];
    }

    /**
     * Mirrors WorkPlacementController::rejectDangerousAssignmentAttachments()'s
     * checks (same dangerous-MIME list, same empty-file rejection, same PDF
     * extension/content consistency check), scoped to the single `report` file.
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $file = $this->file('report');
            if (! $file instanceof \Illuminate\Http\UploadedFile) {
                return;
            }

            if ($file->getSize() <= 0) {
                $validator->errors()->add('report', 'Empty files cannot be uploaded as a report.');
                return;
            }

            $dangerousMimes = [
                'application/x-dosexec',
                'application/x-msdownload',
                'application/x-executable',
                'application/x-elf',
                'application/x-sharedlib',
                'application/x-mach-binary',
                'application/octet-stream-executable',
            ];
            $mime = strtolower((string) $file->getMimeType());
            if (in_array($mime, $dangerousMimes, true)) {
                $validator->errors()->add('report', 'Executable and binary program files are not allowed.');
                return;
            }

            $ext = strtolower($file->getClientOriginalExtension());
            if ($ext === 'pdf' && ! str_contains($mime, 'pdf') && ! str_contains($mime, 'octet-stream')) {
                $validator->errors()->add('report', 'The uploaded file content does not match a valid PDF document.');
            }
        });
    }
}
