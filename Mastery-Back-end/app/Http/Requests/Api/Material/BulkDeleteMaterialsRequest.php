<?php

namespace App\Http\Requests\Api\Material;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Body for POST /api/materials/bulk-delete.
 *
 * { "material_ids": [1, 2, 3] }
 *
 * learning_materials.id is a plain auto-increment integer (not a uuid, unlike
 * questions.id) — see the create_learning_materials_table migration.
 *
 * Duplicate ids are rejected explicitly (422), never silently deduplicated,
 * and a nonexistent id likewise fails validation up front — consistent with
 * BulkRetireQuestionsRequest's "no silent partial success / no silent magic"
 * convention for bulk actions in this codebase.
 *
 * Authorization (LearningMaterialPolicy::delete) is enforced by the
 * controller, matching every other Material/Question request class here.
 */
class BulkDeleteMaterialsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'material_ids' => ['required', 'array', 'min:1'],
            'material_ids.*' => ['required', 'integer', 'distinct', 'exists:learning_materials,id'],
        ];
    }
}
