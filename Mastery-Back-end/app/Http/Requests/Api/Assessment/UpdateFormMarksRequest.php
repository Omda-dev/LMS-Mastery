<?php

namespace App\Http\Requests\Api\Assessment;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Body for PATCH /api/assessments/{assessment}/forms/{form}/marks — manual
 * override of AI-allocated question marks, scoped to one specific generated
 * form (see the completed audit: Form Assembly is the chosen editing
 * surface, not Assessment Builder).
 *
 * {
 *   "items": [
 *     { "id": "<assessment_form_question_id>", "points": 2 },
 *     { "id": "<assessment_form_question_id>", "points": 7 }
 *   ]
 * }
 *
 * Authorization stays in the controller (Gate::authorize('update', $assessment)
 * — the exact same ability AssessmentBlueprintController::update() already
 * uses), matching StoreAttemptAnswerRequest/StoreAttemptViolationRequest's
 * convention rather than AssembleFormsRequest's self-authorizing one.
 *
 * This class validates only what a single item, in isolation, must satisfy:
 * a well-formed id that actually belongs to THIS form, a non-negative mark
 * with at most 2 decimal places, and a mark that does not by itself exceed
 * the assessment's total. Whether the submitted set is the form's COMPLETE
 * item set, whether the form is locked by an existing attempt, and whether
 * the full set sums to exactly the blueprint's total_marks are cross-entity
 * checks that belong in the controller (mirrors AttemptController's own
 * split between FormRequest-level shape checks and controller-level
 * ownership/state checks).
 */
class UpdateFormMarksRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1'],
            'items.*.id' => [
                'required',
                'uuid',
                'distinct',
                Rule::exists('assessment_form_questions', 'id')->where(
                    fn ($query) => $query->where('form_id', $this->route('form')?->id)
                ),
            ],
            'items.*.points' => ['required', 'numeric', 'min:0'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $assessment = $this->route('assessment');
            $totalMarks = (float) ($assessment?->blueprint?->total_marks ?? 0);
            $items = (array) $this->input('items', []);

            foreach ($items as $index => $item) {
                $points = $item['points'] ?? null;
                if (! is_numeric($points)) {
                    continue; // already caught by the 'numeric' rule above
                }

                $value = (float) $points;

                // Cents-safe precision check — never a string/regex check on
                // a float, which can be misled by how PHP happens to stringify
                // a given value. round($value*100) is an integer number of
                // cents iff $value had at most 2 decimal places to begin with.
                if (abs(round($value * 100) - ($value * 100)) > 0.001) {
                    $validator->errors()->add("items.{$index}.points", 'Marks may have at most 2 decimal places.');
                }

                if ($totalMarks > 0 && $value > $totalMarks) {
                    $validator->errors()->add(
                        "items.{$index}.points",
                        "A single question's marks ({$value}) cannot exceed the assessment's total marks ({$totalMarks})."
                    );
                }
            }
        }];
    }
}
