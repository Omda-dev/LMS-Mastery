<?php

namespace App\Http\Requests\Api\Assessment;

use App\Enums\QuestionType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SaveBlueprintRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'total_marks' => ['required', 'numeric', 'gt:0', 'max:999999.99'],
            'rows' => ['required', 'array', 'min:1'],
            'rows.*.topic_id' => ['required', 'uuid', 'distinct', 'exists:topics,id'],
            'rows.*.weight_percentage' => ['required', 'numeric', 'gt:0', 'max:100'],
            'rows.*.easy_count' => ['required', 'integer', 'min:0', 'max:1000'],
            'rows.*.medium_count' => ['required', 'integer', 'min:0', 'max:1000'],
            'rows.*.hard_count' => ['required', 'integer', 'min:0', 'max:1000'],
            'rows.*.session_ids' => ['nullable', 'array'],
            'rows.*.session_ids.*' => ['string'],
            'type_counts' => ['required', 'array', 'min:1'],
            'type_counts.*.question_type' => ['required', 'distinct', Rule::in(QuestionType::values())],
            'type_counts.*.item_count' => ['required', 'integer', 'min:0', 'max:1000'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            $rows = $this->input('rows', []);
            $types = $this->input('type_counts', []);
            $weight = collect($rows)->sum(fn ($row) => (float) ($row['weight_percentage'] ?? 0));
            $rowItems = collect($rows)->sum(fn ($row) => (int) ($row['easy_count'] ?? 0) + (int) ($row['medium_count'] ?? 0) + (int) ($row['hard_count'] ?? 0));
            $typeItems = collect($types)->sum(fn ($row) => (int) ($row['item_count'] ?? 0));

            if (abs($weight - 100) > 0.001) {
                $validator->errors()->add('rows', 'Topic weights must total exactly 100%.');
            }
            if ($rowItems < 1) {
                $validator->errors()->add('rows', 'The blueprint must require at least one item.');
            }
            if ($rowItems !== $typeItems) {
                $validator->errors()->add('type_counts', 'Question type counts must equal the total topic/difficulty item count.');
            }
        }];
    }
}
