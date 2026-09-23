<?php

namespace App\Http\Requests\Api\Material;

use App\Enums\RoleEnum;
use App\Models\Group;
use App\Policies\LearningMaterialPolicy;
use Illuminate\Foundation\Http\FormRequest;

class StoreLearningMaterialRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        if (! $user) {
            return false;
        }

        return app(LearningMaterialPolicy::class)->create($user);
    }

    protected function prepareForValidation(): void
    {
        $groupId = $this->input('group_id') ?: $this->input('groupId');
        if (is_string($groupId) && trim($groupId) !== '') {
            $this->merge(['group_id' => trim($groupId)]);
        }
    }

    public function rules(): array
    {
        $allowedExtensions = 'pdf,docx,pptx,xlsx,txt,md';

        return [
            'file' => [
                'required_without:files', 'nullable', 'file', 'max:51200',
                "extensions:$allowedExtensions",
            ],
            'files' => ['required_without:file', 'nullable', 'array'],
            'files.*' => [
                'file', 'max:51200',
                "extensions:$allowedExtensions",
            ],
            'relative_paths' => ['nullable', 'array'],
            'relative_paths.*' => ['nullable', 'string'],
            'session_node_ids' => ['nullable', 'array'],
            'session_node_ids.*' => ['nullable', 'uuid', 'exists:academic_nodes,id'],
            'diploma_node_id' => ['required', 'uuid', 'exists:academic_nodes,id'],
            'course_node_id' => ['nullable', 'uuid', 'exists:academic_nodes,id'],
            'session_node_id' => ['nullable', 'uuid', 'exists:academic_nodes,id'],
            // Optional cohort(s). Academic and instructor uploads may target
            // one or several groups; the file is stored once per group.
            'group_id' => ['nullable', 'uuid', 'exists:groups,id'],
            'group_ids' => ['nullable', 'array'],
            'group_ids.*' => ['uuid', 'distinct', 'exists:groups,id'],
            'topic_id' => ['nullable', 'uuid', 'exists:topics,id'],
            'diploma' => ['nullable', 'string', 'max:100'],
            'session' => ['nullable', 'string', 'max:100'],
            'group' => ['nullable', 'string', 'max:100'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $files = $this->file('files') ?: ($this->file('file') ? [$this->file('file')] : []);
            $dangerousMimes = [
                'application/x-dosexec',
                'application/x-msdownload',
                'application/x-executable',
                'application/x-elf',
                'application/x-sharedlib',
                'application/x-mach-binary',
                'application/octet-stream-executable',
            ];

            $user = $this->user();
            $isAcademic = $user && $user->hasRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);
            $isTopicUpload = filled($this->input('topic_id'));
            if ($isAcademic && ! $isTopicUpload) {
                $groupIds = $this->input('group_ids');
                if (! is_array($groupIds) || $groupIds === []) {
                    $single = $this->input('group_id');
                    $groupIds = filled($single) ? [$single] : [];
                }
                if (empty(array_filter($groupIds))) {
                    $validator->errors()->add('group_ids', 'Choose at least one group. The material will appear only in the selected groups.');
                    return;
                }
            }

            $selectedGroupIds = $this->input('group_ids');
            if (! is_array($selectedGroupIds) || $selectedGroupIds === []) {
                $single = $this->input('group_id');
                $selectedGroupIds = filled($single) ? [$single] : [];
            }
            $selectedGroupIds = array_values(array_filter($selectedGroupIds));
            if (! $isTopicUpload && $selectedGroupIds !== [] && $user && $user->hasAnyRole([
                RoleEnum::ACADEMIC_ADMINISTRATOR->value,
                RoleEnum::INSTRUCTOR->value,
            ])) {
                $selectedGroups = Group::query()->whereIn('id', $selectedGroupIds)->get();
                $ended = $selectedGroups->first(fn (Group $group) => $group->isEnded());
                if ($ended) {
                    $validator->errors()->add('group_ids', Group::ENDED_GROUP_UPLOAD_MESSAGE);
                } elseif ($selectedGroups->first(fn (Group $group) => ! $group->isActive())) {
                    $validator->errors()->add('group_ids', Group::UPLOAD_REQUIRES_ACTIVE_MESSAGE);
                }
            }

            foreach ($files as $file) {
                if (! $file instanceof \Illuminate\Http\UploadedFile) {
                    continue;
                }

                if ($file->getSize() <= 0) {
                    $validator->errors()->add('file', 'Empty files cannot be uploaded as learning materials.');
                    return;
                }

                $mime = strtolower((string) $file->getMimeType());
                if (in_array($mime, $dangerousMimes, true)) {
                    $validator->errors()->add('file', 'Executable and binary program files are not allowed.');
                    return;
                }

                $ext = strtolower($file->getClientOriginalExtension());
                // Specific consistency check for PDF
                if ($ext === 'pdf' && ! str_contains($mime, 'pdf') && ! str_contains($mime, 'octet-stream')) {
                    $validator->errors()->add('file', 'The uploaded file content does not match a valid PDF document.');
                    return;
                }
            }
        });
    }

    public function messages(): array
    {
        $unsupported = 'Unsupported file type. Allowed formats: PDF, DOCX, PPTX, XLSX, TXT, MD.';

        return [
            'file.uploaded' => 'The selected file exceeds PHP\'s upload limit. Please increase upload_max_filesize.',
            'files.*.uploaded' => 'One or more files exceed PHP\'s upload limit. Please increase upload_max_filesize.',
            'file.extensions' => $unsupported,
            'files.*.extensions' => $unsupported,
        ];
    }
}
