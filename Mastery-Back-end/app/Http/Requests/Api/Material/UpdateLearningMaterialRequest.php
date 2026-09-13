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
        $name = $this->input('name');
        $diploma = $this->input('diploma');
        $session = $this->input('session');

        $this->merge([
            'name' => is_string($name)
                ? trim($name)
                : $name,

            'diploma' => is_string($diploma)
                ? trim($diploma)
                : $diploma,

            'session' => is_string($session)
                ? trim($session)
                : $session,
        ]);
    }

    public function rules(): array
    {
        $allowedExtensions = 'pdf,doc,docx,ppt,pptx,xls,xlsx,csv,tsv,json,yaml,yml,xml,ipynb,md,markdown,txt,rst,py,java,cpp,c,cs,js,ts,jsx,tsx,go,rs,sh,kt,swift,php,rb,sql,html,css';

        return [
            // Replacing the file is optional — an edit may change metadata alone.
            'file' => [
                'sometimes',
                'file',
                'max:51200',
                "extensions:$allowedExtensions",
            ],

            'name' => [
                'sometimes',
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
}
