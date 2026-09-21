<?php

namespace App\Http\Requests\Api\Assessment;

use App\Enums\QuestionType;
use App\Enums\RoleEnum;
use App\Exceptions\QuestionBankTargetException;
use App\Models\AcademicScopeAssignment;
use App\Models\Topic;
use App\Services\AI\QuestionBankTargetResolver;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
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
            'rows.*.easy_count' => ['required', 'integer', 'min:0', 'max:1000'],
            'rows.*.medium_count' => ['required', 'integer', 'min:0', 'max:1000'],
            'rows.*.hard_count' => ['required', 'integer', 'min:0', 'max:1000'],
            'rows.*.session_ids' => ['nullable', 'array'],
            'rows.*.session_ids.*' => ['string', 'distinct'],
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
            $rowItems = collect($rows)->sum(fn ($row) => (int) ($row['easy_count'] ?? 0) + (int) ($row['medium_count'] ?? 0) + (int) ($row['hard_count'] ?? 0));
            $typeItems = collect($types)->sum(fn ($row) => (int) ($row['item_count'] ?? 0));

            if ($rowItems < 1) {
                $validator->errors()->add('rows', 'The blueprint must require at least one item.');
            }
            if ($rowItems !== $typeItems) {
                $validator->errors()->add('type_counts', 'Question type counts must equal the total topic/difficulty item count.');
            }

            $this->validateInstructorTopicScope($validator);
            $this->validateSessionIds($validator);
        }];
    }

    /**
     * An Instructor may only build a blueprint from topics whose diploma is one
     * they are assigned to via AcademicScopeAssignment. Academic Administrators
     * are unrestricted, consistent with the rest of academic governance; a
     * System Administrator never reaches here (blocked by the controller's
     * `update` gate) and is never granted Academic Administrator behaviour.
     *
     * Pure LMS data check (Topic.diploma_node_id -> AcademicScopeAssignment) —
     * it never contacts the AI Question Bank service.
     */
    private function validateInstructorTopicScope(Validator $validator): void
    {
        $user = $this->user();

        if (! $user
            || ! $user->hasRole(RoleEnum::INSTRUCTOR->value)
            || $user->hasRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value)) {
            return;
        }

        $rows = (array) $this->input('rows', []);

        $topicIds = collect($rows)
            ->pluck('topic_id')
            ->filter(fn ($id) => is_string($id) && $id !== '')
            ->unique()
            ->values();

        if ($topicIds->isEmpty()) {
            return;
        }

        $allowedDiplomaNodeIds = AcademicScopeAssignment::query()
            ->where('user_id', $user->id)
            ->whereNotNull('diploma_node_id')
            ->pluck('diploma_node_id')
            ->map(fn ($id) => (string) $id)
            ->all();

        $topicDiplomaNodeIds = Topic::query()
            ->whereIn('id', $topicIds->all())
            ->pluck('diploma_node_id', 'id');

        $upcomingTopicIds = Topic::query()
            ->whereIn('id', $topicIds->all())
            ->whereHas('parentTopic', fn ($parent) => $parent
                ->where('kind', Topic::KIND_GROUP)
                ->where('status', Topic::STATUS_UPCOMING))
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->all();

        foreach ($rows as $index => $row) {
            $topicId = is_array($row) ? ($row['topic_id'] ?? null) : null;
            if (! is_string($topicId) || $topicId === '') {
                continue;
            }

            if (in_array($topicId, $upcomingTopicIds, true)) {
                $validator->errors()->add(
                    "rows.{$index}.topic_id",
                    'This topic belongs to upcoming curriculum and is not yet operational.'
                );
            }

            $diplomaNodeId = $topicDiplomaNodeIds->get($topicId);
            $diplomaNodeId = $diplomaNodeId === null ? null : (string) $diplomaNodeId;

            if ($diplomaNodeId === null || ! in_array($diplomaNodeId, $allowedDiplomaNodeIds, true)) {
                $validator->errors()->add(
                    "rows.{$index}.topic_id",
                    'This topic belongs to a diploma outside your assigned academic scope.'
                );
            }
        }
    }

    /**
     * Phase SV-1: every non-empty `rows.*.session_ids` entry must actually
     * belong to the academic module the row's Topic resolves to. Frontend
     * restriction (AssessmentBuilder.jsx only offers `mod.sessions`) is not
     * sufficient on its own — a crafted request must be rejected here too.
     *
     * Reuses the project's existing, conservative Topic -> AI module mapping
     * (QuestionBankTargetResolver::forTopic(), the same resolver Phase 3 AI
     * generation uses) rather than a second matching algorithm. That resolver
     * is DB-only (AcademicNode / modules / sessions_chatbot tables) — it makes
     * no HTTP call to the AI service, so calling it here introduces no AI
     * network coupling, only a read of already-ingested academic data.
     *
     * Empty/null session_ids is preserved as "every session in the module" /
     * no restriction, exactly as before SV-1 — a row in that shape never
     * needs (and never triggers) module resolution at all, so a topic with no
     * matching AI module remains perfectly valid as long as its blueprint row
     * does not try to restrict it to specific sessions.
     */
    private function validateSessionIds(Validator $validator): void
    {
        $rows = (array) $this->input('rows', []);
        if ($rows === []) {
            return;
        }

        $topicIds = collect($rows)
            ->pluck('topic_id')
            ->filter(fn ($id) => is_string($id) && $id !== '')
            ->unique()
            ->values();

        if ($topicIds->isEmpty()) {
            return;
        }

        $topics = Topic::query()->whereIn('id', $topicIds->all())->get()->keyBy('id');
        $resolver = app(QuestionBankTargetResolver::class);

        foreach ($rows as $index => $row) {
            if (! is_array($row)) {
                continue;
            }

            $sessionIds = $row['session_ids'] ?? null;
            if (! is_array($sessionIds) || $sessionIds === []) {
                // null/[] => "every session in the module" — unchanged semantics.
                continue;
            }

            $topicId = $row['topic_id'] ?? null;
            $topic = is_string($topicId) ? $topics->get($topicId) : null;
            if (! $topic) {
                // topic_id itself already failed the `exists:topics,id` rule
                // (or the instructor-scope check above) — don't pile on a
                // second, confusing error for the same row.
                continue;
            }

            try {
                // Empty $requestedSessionIds only resolves diploma + module —
                // it never throws sessions_outside_module.
                $target = $resolver->forTopic($topic, []);
            } catch (QuestionBankTargetException) {
                $validator->errors()->add(
                    "rows.{$index}.session_ids",
                    "This topic cannot be safely mapped to a single academic module, so its sessions cannot be validated."
                );
                continue;
            }

            $validSessionIds = DB::table('sessions_chatbot')
                ->where('diploma_id', $target->diplomaId)
                ->where('module_id', (int) $target->moduleId)
                ->pluck('session_id')
                ->map(fn ($id) => (string) $id)
                ->all();

            foreach ($sessionIds as $position => $sessionId) {
                if (! is_string($sessionId) || ! in_array($sessionId, $validSessionIds, true)) {
                    $validator->errors()->add(
                        "rows.{$index}.session_ids.{$position}",
                        'This session does not belong to the selected topic\'s module.'
                    );
                }
            }
        }
    }
}
