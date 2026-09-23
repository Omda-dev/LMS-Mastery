<?php

namespace App\Http\Controllers\Api;

use App\Enums\QuestionStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Topic\ReorderTopicsRequest;
use App\Http\Requests\Api\Topic\StoreTopicRequest;
use App\Http\Requests\Api\Topic\UpdateTopicRequest;
use App\Http\Resources\TopicResource;
use App\Models\AcademicNode;
use App\Models\CourseSession;
use App\Models\Group;
use App\Models\LearningMaterial;
use App\Models\SessionTopic;
use App\Models\Topic;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class TopicController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Topic::class);

        $topics = Topic::query()
            ->operational()
            ->when($request->filled('diploma_node_id'), fn ($query) => $query->where('diploma_node_id', $request->string('diploma_node_id')->value()))
            // Question Bank "All Topics" filter: an opt-in narrowing to only
            // topics with at least one question in question_bank (any
            // status — see the audit). Absent/false, behavior is unchanged.
            ->when($request->boolean('in_question_bank'), fn ($query) => $query->whereHas('questions'))
            ->ordered()
            ->get();

        return $this->success(TopicResource::collection($topics), 'Active topics retrieved successfully');
    }

    public function taxonomy(AcademicNode $diploma): JsonResponse
    {
        Gate::authorize('viewTaxonomy', Topic::class);
        $this->ensureDiploma($diploma);

        $groups = $this->taxonomyQuery($diploma)
            ->groups()
            ->with([
                'academicGroup',
                'courseNode',
                'sessionNode',
                'children' => fn ($query) => $query
                    ->with(['courseNode', 'sessionNode'])
                    ->withCount($this->referenceCounts())
                    ->ordered(),
            ])
            ->get();

        return $this->success([
            'diploma' => [
                'id' => $diploma->id,
                'name' => $diploma->title,
            ],
            'groups' => TopicResource::collection($groups),
        ], 'Topic taxonomy retrieved successfully');
    }

    public function store(StoreTopicRequest $request): JsonResponse
    {
        Gate::authorize('create', Topic::class);
        $validated = $request->validated();
        $diploma = AcademicNode::query()->findOrFail($validated['diploma_node_id']);
        $this->ensureDiploma($diploma);
        $parent = $this->validatedParent($validated['parent_topic_id'] ?? null, $diploma, $validated['kind']);
        $this->ensureUniqueName($validated['name'], $diploma->id, $parent?->id, $validated['kind']);
        [$course, $session] = $this->validatedSessionPlacement(
            $validated['course_node_id'] ?? $parent?->course_node_id,
            $validated['session_node_id'] ?? $parent?->session_node_id,
            $diploma,
        );

        $topic = Topic::create([
            'diploma_node_id' => $diploma->id,
            'parent_topic_id' => $parent?->id,
            'academic_group_id' => $validated['kind'] === Topic::KIND_GROUP
                ? $this->validatedAcademicGroup($validated['academic_group_id'] ?? null, $diploma)?->id
                : null,
            'course_node_id' => $course?->id,
            'session_node_id' => $session?->id,
            'name' => $validated['name'],
            'kind' => $validated['kind'],
            'status' => $validated['kind'] === Topic::KIND_GROUP ? Topic::STATUS_UPCOMING : Topic::STATUS_ACTIVE,
            'display_order' => $validated['display_order'] ?? 0,
        ]);

        $this->syncTopicSession($topic, $session);

        return $this->success(TopicResource::make($topic->fresh(['courseNode', 'sessionNode', 'academicGroup'])), ucfirst($topic->kind).' created successfully', 201);
    }

    public function update(UpdateTopicRequest $request, Topic $topic): JsonResponse
    {
        Gate::authorize('update', $topic);
        $validated = $request->validated();
        $parentId = array_key_exists('parent_topic_id', $validated)
            ? $validated['parent_topic_id']
            : $topic->parent_topic_id;
        $parent = $this->validatedParent($parentId, $topic->diploma, $topic->kind, $topic);
        $name = $validated['name'] ?? $topic->name;
        $this->ensureUniqueName($name, $topic->diploma_node_id, $parent?->id, $topic->kind, $topic->id);

        $parentChanged = $topic->kind === Topic::KIND_TOPIC
            && array_key_exists('parent_topic_id', $validated)
            && (string) $topic->parent_topic_id !== (string) ($parent?->id);

        if ($parentChanged && ! array_key_exists('display_order', $validated)) {
            $validated['display_order'] = (int) Topic::query()
                ->where('parent_topic_id', $parent?->id)
                ->max('display_order') + 1;
        }

        $payload = [
            ...$validated,
            'parent_topic_id' => $parent?->id,
        ];

        if ($topic->kind === Topic::KIND_GROUP && array_key_exists('academic_group_id', $validated)) {
            $payload['academic_group_id'] = $this->validatedAcademicGroup(
                $validated['academic_group_id'] ?? null,
                $topic->diploma,
            )?->id;
        } else {
            unset($payload['academic_group_id']);
        }

        if (array_key_exists('course_node_id', $validated) || array_key_exists('session_node_id', $validated)) {
            [$course, $session] = $this->validatedSessionPlacement(
                $validated['course_node_id'] ?? $topic->course_node_id,
                $validated['session_node_id'] ?? $topic->session_node_id,
                $topic->diploma,
            );
            $payload['course_node_id'] = $course?->id;
            $payload['session_node_id'] = $session?->id;
        }

        $topic->update($payload);

        if (array_key_exists('course_node_id', $payload) || array_key_exists('session_node_id', $payload)) {
            $session = $topic->fresh('sessionNode')?->sessionNode;
            $this->syncTopicSession($topic, $session);
            if ($topic->kind === Topic::KIND_GROUP) {
                $sessionNode = $payload['session_node_id']
                    ? AcademicNode::query()->find($payload['session_node_id'])
                    : null;
                $topic->children()->get()->each(function (Topic $child) use ($payload, $sessionNode) {
                    $child->update([
                        'course_node_id' => $payload['course_node_id'] ?? null,
                        'session_node_id' => $payload['session_node_id'] ?? null,
                    ]);
                    $this->syncTopicSession($child, $sessionNode);
                });
            }
        }

        return $this->success(TopicResource::make($topic->fresh(['courseNode', 'sessionNode', 'academicGroup'])), ucfirst($topic->kind).' updated successfully');
    }

    public function sessions(Topic $topic): JsonResponse
    {
        Gate::authorize('viewAny', Topic::class);

        // 1. Direct SessionTopics
        $sessionTopics = $topic->sessionTopics()
            ->with(['session'])
            ->get();

        $sessions = $sessionTopics->map(function ($st) {
            $session = $st->session;
            $title = $session?->academicNode?->title ?: ('Session ' . ($session?->sequence ?? '?'));
            return [
                'id' => $st->course_session_id,
                'sequence' => $session?->sequence,
                'name' => $title,
                'crm_external_id' => $session?->crm_external_id,
                'chatbot_session_id' => $session?->chatbot_session_id ?? ($session?->sequence ? "1_{$session->sequence}" : null),
            ];
        })->filter(fn ($s) => ! empty($s['id']))->sortBy('sequence')->values();

        // 2. If no direct session topics, scope specifically to the topic's course/module node
        if ($sessions->isEmpty()) {
            $diplomaId = $topic->diploma_node_id;

            $courseNodes = \App\Models\AcademicNode::query()
                ->when($diplomaId, fn ($q) => $q->where('parent_id', $diplomaId))
                ->where('level', 'course')
                ->get();

            $matchedCourse = null;
            foreach ($courseNodes as $cNode) {
                if ($cNode->title && stripos($topic->name, $cNode->title) !== false) {
                    $matchedCourse = $cNode;
                    break;
                }
            }

            if (! $matchedCourse && preg_match('/(?:Course|Module)\s*(\d+)/i', $topic->name, $m)) {
                $num = $m[1];
                foreach ($courseNodes as $cNode) {
                    if (preg_match('/(?:Course|Module)\s*' . $num . '\b/i', $cNode->title)) {
                        $matchedCourse = $cNode;
                        break;
                    }
                }
            }

            if ($matchedCourse) {
                $sessionNodes = \App\Models\AcademicNode::query()
                    ->where('parent_id', $matchedCourse->id)
                    ->where('level', 'session')
                    ->get()
                    ->keyBy('id');

                $courseSessions = \App\Models\CourseSession::query()
                    ->whereIn('academic_node_id', $sessionNodes->keys())
                    ->orderBy('sequence')
                    ->get();

                $sessions = $courseSessions->map(function ($cs) use ($sessionNodes) {
                    $node = $cs->academic_node_id ? $sessionNodes->get($cs->academic_node_id) : null;
                    $title = $node?->title ?: "Session {$cs->sequence}";

                    $modNum = isset($num) && is_numeric($num) ? (int) $num : 1;
                    return [
                        'id' => $cs->id,
                        'sequence' => $cs->sequence,
                        'name' => $title,
                        'crm_external_id' => $cs->crm_external_id,
                        'chatbot_session_id' => $cs->chatbot_session_id ?? "{$modNum}_{$cs->sequence}",
                    ];
                })->values();
            }
        }

        return $this->success(['items' => $sessions], 'Topic sessions retrieved successfully');
    }

    public function reorder(ReorderTopicsRequest $request): JsonResponse
    {
        Gate::authorize('reorder', Topic::class);
        $validated = $request->validated();
        $diploma = AcademicNode::query()->findOrFail($validated['diploma_node_id']);
        $this->ensureDiploma($diploma);
        $topics = Topic::query()->whereIn('id', collect($validated['items'])->pluck('id'))->get()->keyBy('id');

        if ($topics->count() !== count($validated['items']) || $topics->contains(fn (Topic $topic) => $topic->diploma_node_id !== $diploma->id)) {
            throw ValidationException::withMessages([
                'items' => ['Every reordered item must belong to the selected diploma.'],
            ]);
        }

        DB::transaction(function () use ($validated, $topics) {
            foreach ($validated['items'] as $item) {
                $topics[$item['id']]->update(['display_order' => $item['display_order']]);
            }
        });

        return $this->success(null, 'Topic order updated successfully');
    }

    public function destroy(Topic $topic): JsonResponse
    {
        Gate::authorize('delete', $topic);

        if ($topic->kind === Topic::KIND_GROUP) {
            $children = $topic->children()->get();
            $deleted = ['id' => $topic->id, 'name' => $topic->name, 'kind' => $topic->kind];

            try {
                DB::transaction(function () use ($children, $topic) {
                    foreach ($children as $child) {
                        $this->detachTopicLinks($child);
                        $child->delete();
                    }
                    $this->detachTopicLinks($topic);
                    $topic->delete();
                });
            } catch (QueryException $exception) {
                Log::error('Topic group delete blocked by database references', [
                    'topic_id' => $topic->id,
                    'exception' => $exception,
                ]);

                return $this->deletionRefused($topic, $this->referenceSummary($topic));
            }

            return $this->success($deleted, 'Topic group deleted successfully');
        }

        $deleted = ['id' => $topic->id, 'name' => $topic->name, 'kind' => $topic->kind];

        try {
            DB::transaction(function () use ($topic) {
                $this->detachTopicLinks($topic);
                $topic->delete();
            });
        } catch (QueryException $exception) {
            Log::error('Topic delete blocked by database references', [
                'topic_id' => $topic->id,
                'exception' => $exception,
            ]);

            return $this->deletionRefused($topic, $this->referenceSummary($topic));
        }

        return $this->success($deleted, ucfirst($deleted['kind']).' deleted successfully');
    }

    public function retire(Request $request, Topic $topic): JsonResponse
    {
        Gate::authorize('retire', $topic);

        if ($topic->kind === Topic::KIND_GROUP && $topic->status === Topic::STATUS_UPCOMING) {
            return response()->json([
                'message' => 'Activate this topic group before retiring it.',
                'code' => 'upcoming_group_not_retired',
            ], 409);
        }

        if ($topic->kind === Topic::KIND_GROUP && $topic->children()->active()->exists()) {
            return response()->json([
                'message' => 'Retire or move the active topics in this group first.',
                'code' => 'topic_group_not_empty',
            ], 409);
        }

        $topic->update([
            'status' => Topic::STATUS_RETIRED,
            'retired_at' => now(),
            'retired_by' => $request->user()->id,
        ]);

        return $this->success(TopicResource::make($topic->fresh()), ucfirst($topic->kind).' retired successfully');
    }

    public function reactivate(Topic $topic): JsonResponse
    {
        Gate::authorize('reactivate', $topic);

        if ($topic->status === Topic::STATUS_UPCOMING) {
            return response()->json([
                'message' => 'Activate this upcoming topic group instead of reactivating it.',
                'code' => 'upcoming_group_use_activate',
            ], 409);
        }

        if ($topic->kind === Topic::KIND_TOPIC && (! $topic->parent || $topic->parent->status !== Topic::STATUS_ACTIVE)) {
            return response()->json([
                'message' => 'Reactivate the parent topic group first.',
                'code' => 'inactive_parent_group',
            ], 409);
        }

        $topic->update([
            'status' => Topic::STATUS_ACTIVE,
            'retired_at' => null,
            'retired_by' => null,
        ]);

        return $this->success(TopicResource::make($topic->fresh()), ucfirst($topic->kind).' reactivated successfully');
    }

    public function activate(Topic $topic): JsonResponse
    {
        Gate::authorize('activate', $topic);

        if ($topic->kind !== Topic::KIND_GROUP) {
            throw ValidationException::withMessages([
                'status' => ['Only topic groups can be activated.'],
            ]);
        }

        if ($topic->status !== Topic::STATUS_UPCOMING) {
            throw ValidationException::withMessages([
                'status' => ['Only upcoming topic groups can be activated.'],
            ]);
        }

        // Activate this group only. Sibling Active/Retired groups and every
        // topic parent_topic_id stay exactly as they are.
        $topic->update([
            'status' => Topic::STATUS_ACTIVE,
        ]);

        return $this->success(TopicResource::make($topic->fresh()), 'Topic group activated successfully');
    }

    private function taxonomyQuery(AcademicNode $diploma): Builder
    {
        return Topic::query()
            ->where('diploma_node_id', $diploma->id)
            ->withCount($this->referenceCounts())
            ->ordered();
    }

    private function referenceCounts(): array
    {
        return [
            'questions',
            'questions as approved_questions_count' => fn ($query) => $query->where('status', QuestionStatus::APPROVED->value),
            'masteryScores as mastery_records_count',
            'planItems',
        ];
    }

    private function referenceSummary(Topic $topic): array
    {
        return [
            ...$this->usageReferences($topic),
            'child_topics' => $topic->children()->count(),
        ];
    }

    private function detachTopicLinks(Topic $topic): void
    {
        DB::table('session_topic')->where('topic_id', $topic->id)->delete();
        DB::table('session_topics')->where('topic_id', $topic->id)->delete();
        LearningMaterial::query()->where('topic_id', $topic->id)->update(['topic_id' => null]);
    }

    private function usageReferences(Topic $topic): array
    {
        return [
            'questions' => $topic->questions()->count(),
            'mastery_records' => $topic->masteryScores()->count(),
            'plan_items' => $topic->planItems()->count(),
            'blueprint_rules' => $topic->blueprintTopicRules()->count(),
            'mastery_evidences' => $topic->masteryEvidences()->count(),
            'session_links' => $topic->sessionTopics()->count(),
            'blueprint_rows' => $topic->assessmentBlueprintRows()->count(),
            'smart_groups' => $topic->focusedSmartGroups()->count(),
            'learning_materials' => $topic->learningMaterials()->count(),
        ];
    }

    private function deletionRefused(Topic $topic, array $references): JsonResponse
    {
        $kind = $topic->kind === Topic::KIND_GROUP ? 'topic group' : 'topic';
        $parts = [];
        $labels = [
            'questions' => 'question',
            'mastery_records' => 'mastery record',
            'plan_items' => 'plan item',
            'child_topics' => 'child topic',
            'blueprint_rules' => 'blueprint rule',
            'mastery_evidences' => 'mastery evidence',
            'session_links' => 'session link',
            'blueprint_rows' => 'blueprint row',
            'smart_groups' => 'smart group',
            'learning_materials' => 'learning material',
        ];

        foreach ($labels as $key => $label) {
            $count = (int) ($references[$key] ?? 0);
            if ($count < 1) {
                continue;
            }
            $parts[] = $count.' '.$label.($count === 1 ? '' : 's');
        }

        $message = 'Cannot delete '.$kind.' "'.$topic->name.'".';
        if ($parts !== []) {
            $message .= ' This '.$kind.' is referenced by: '.implode(', ', $parts).'. Retire the topic instead.';
        }

        return response()->json([
            'success' => false,
            'message' => $message,
            'code' => 'topic_in_use',
            'references' => $references,
            'can_retire' => true,
            'data' => [
                'id' => $topic->id,
                'name' => $topic->name,
                'kind' => $topic->kind,
            ],
        ], 409);
    }

    private function ensureDiploma(AcademicNode $diploma): void
    {
        if ($diploma->level !== 'diploma') {
            throw ValidationException::withMessages([
                'diploma_node_id' => ['The selected academic node must be a diploma.'],
            ]);
        }
    }

    /**
     * @return array{0: AcademicNode|null, 1: AcademicNode|null}
     */
    private function validatedSessionPlacement(?string $courseId, ?string $sessionId, AcademicNode $diploma): array
    {
        if (! $courseId && ! $sessionId) {
            return [null, null];
        }

        if (! $courseId || ! $sessionId) {
            throw ValidationException::withMessages([
                'session_node_id' => ['Choose both a course and a session from this diploma.'],
            ]);
        }

        $course = AcademicNode::query()
            ->where('id', $courseId)
            ->where('level', 'course')
            ->where('parent_id', $diploma->id)
            ->first();

        if (! $course) {
            throw ValidationException::withMessages([
                'course_node_id' => ['The selected course does not belong to this diploma.'],
            ]);
        }

        $session = AcademicNode::query()
            ->where('id', $sessionId)
            ->where('level', 'session')
            ->where('parent_id', $course->id)
            ->first();

        if (! $session) {
            throw ValidationException::withMessages([
                'session_node_id' => ['The selected session does not belong to the selected course.'],
            ]);
        }

        return [$course, $session];
    }

    private function syncTopicSession(Topic $topic, ?AcademicNode $session): void
    {
        if ($topic->kind !== Topic::KIND_TOPIC) {
            return;
        }

        DB::table('session_topic')->where('topic_id', $topic->id)->delete();
        DB::table('session_topics')->where('topic_id', $topic->id)->delete();

        if (! $session) {
            return;
        }

        DB::table('session_topic')->insert([
            'session_id' => $session->id,
            'topic_id' => $topic->id,
            'display_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $courseSession = CourseSession::query()
            ->where('academic_node_id', $session->id)
            ->first();

        if ($courseSession) {
            // Pivot id is a UUID with no DB default, so insert through the
            // model — belongsToMany sync leaves id null and Postgres rejects it.
            SessionTopic::query()->create([
                'course_session_id' => $courseSession->id,
                'topic_id' => $topic->id,
                'weight' => 1,
            ]);
        }
    }

    private function validatedAcademicGroup(?string $groupId, AcademicNode $diploma): ?Group
    {
        if (! $groupId) {
            return null;
        }

        $group = Group::query()->find($groupId);
        if (! $group || (string) $group->academic_node_id !== (string) $diploma->id) {
            throw ValidationException::withMessages([
                'academic_group_id' => ['The selected group does not belong to this diploma.'],
            ]);
        }

        if ($group->isEnded()) {
            throw ValidationException::withMessages([
                'academic_group_id' => ['Ended academic groups cannot be linked to a topic group.'],
            ]);
        }

        return $group;
    }

    private function validatedParent(?string $parentId, AcademicNode $diploma, string $kind, ?Topic $existing = null): ?Topic
    {
        if ($kind === Topic::KIND_GROUP) {
            return null;
        }

        $parent = $parentId ? Topic::query()->find($parentId) : null;
        if (! $parent || $parent->kind !== Topic::KIND_GROUP) {
            throw ValidationException::withMessages([
                'parent_topic_id' => ['A topic must belong to a topic group in the same diploma.'],
            ]);
        }

        if ((string) $parent->diploma_node_id !== (string) $diploma->id) {
            throw ValidationException::withMessages([
                'parent_topic_id' => ['The selected topic group does not belong to this diploma.'],
            ]);
        }

        $parentUnchanged = $existing && (string) $existing->parent_topic_id === (string) $parent->id;
        if ($parentUnchanged) {
            return $parent;
        }

        if ($parent->status === Topic::STATUS_RETIRED) {
            throw ValidationException::withMessages([
                'parent_topic_id' => ['Cannot create a topic under a retired group.'],
            ]);
        }

        if (! in_array($parent->status, [Topic::STATUS_UPCOMING, Topic::STATUS_ACTIVE], true)) {
            throw ValidationException::withMessages([
                'parent_topic_id' => ['A topic must belong to an upcoming or active topic group in the same diploma.'],
            ]);
        }

        return $parent;
    }

    private function ensureUniqueName(
        string $name,
        string $diplomaId,
        ?string $parentId,
        string $kind,
        ?string $ignoreId = null,
    ): void
    {
        $duplicate = Topic::query()
            ->where('diploma_node_id', $diplomaId)
            ->where('kind', $kind)
            ->where('parent_topic_id', $parentId)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->when($ignoreId, fn ($query) => $query->where('id', '!=', $ignoreId))
            ->exists();

        if ($duplicate) {
            throw ValidationException::withMessages([
                'name' => ['A topic with this name already exists in the selected group.'],
            ]);
        }
    }
}
