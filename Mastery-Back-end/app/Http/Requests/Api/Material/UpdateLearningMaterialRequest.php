<?php

namespace App\Http\Requests\Api\Material;

use App\Models\LearningMaterial;
use App\Policies\LearningMaterialPolicy;
use Illuminate\Foundation\Http\FormRequest;

class UpdateLearningMaterialRequest extends FormRequest
{
    public function authorize(): bool
    {
        $material = $this->route('material');

        return $material instanceof LearningMaterial
            && $this->user()
            && app(LearningMaterialPolicy::class)->update(
                $this->user(),
                $material,
            );
    }

    protected function prepareForValidation(): void
    {
        $payload = [];
        $name = $this->input('name');
        $diploma = $this->input('diploma');
        $session = $this->input('session');

        if (is_string($name)) {
            $payload['name'] = trim($name);
        } else {
            $this->request->remove('name');
        }

        if (is_string($diploma)) {
            $payload['diploma'] = trim($diploma);
        }

        if (is_string($session)) {
            $payload['session'] = trim($session);
        }

        if ($payload) {
            $this->merge($payload);
        }
    }

    public function rules(): array
    {
        $allowedExtensions = 'pdf,docx,pptx,xlsx,txt,md';

        return [
            // Replacing the file is optional — an edit may change metadata alone.
            'file' => [
                'sometimes',
                'file',
                'max:51200',
                "extensions:$allowedExtensions",
            ],

            'name' => [
                'nullable',
                'string',
                'max:255',
            ],

            'diploma_node_id' => [
                'sometimes',
                'uuid',
                'exists:academic_nodes,id',
            ],

            'session_node_id' => [
                'sometimes',
                'uuid',
                'exists:academic_nodes,id',
            ],

            'course_node_id' => [
                'sometimes',
                'nullable',
                'uuid',
                'exists:academic_nodes,id',
            ],

            'group_id' => [
                'sometimes',
                'uuid',
                'exists:groups,id',
            ],

            'diploma' => [
                'nullable',
                'string',
                'max:100',
            ],

            'session' => [
                'nullable',
                'string',
                'max:100',
            ],

            'group' => [
                'nullable',
                'string',
                'max:100',
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'file.extensions' => 'Unsupported file type. Allowed formats: PDF, DOCX, PPTX, XLSX, TXT, MD.',
        ];
    }
}
