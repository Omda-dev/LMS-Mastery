<?php

namespace App\Http\Controllers\Api\Instructor;

use App\Actions\Groups\CreateSmartGroup;
use App\Actions\Groups\EvaluateSmartGroup;
use App\Actions\Groups\MutateSmartGroupMembers;
use App\Actions\Groups\PreviewSmartGroup;
use App\Actions\Practice\PublishPracticeAssessment;
use App\Enums\GroupStatus;
use App\Enums\GroupType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Instructor\MutateSmartGroupMembersRequest;
use App\Http\Requests\Api\Instructor\PreviewSmartGroupRequest;
use App\Http\Requests\Api\Instructor\StoreSmartGroupRequest;
use App\Http\Requests\Api\Instructor\UpdateSmartGroupRequest;
use App\Http\Requests\Api\Instructor\GenerateAiSmartGroupRequest;
use App\Http\Resources\SmartGroupResource;
use App\Models\AcademicScopeAssignment;
use App\Models\AssessmentBlueprintRow;
use App\Models\CourseSession;
use App\Models\MasteryGroup;
use App\Models\Question;
use App\Models\SmartGroupPracticeExam;
use App\Models\Student;
use App\Models\Topic;
use App\Support\InstructorScopeGuard;
use App\Enums\QuestionDifficulty;
use App\Enums\QuestionSource;
use App\Enums\QuestionStatus;
use App\Enums\QuestionType;
use App\Enums\RoleEnum;
use App\Exceptions\QuestionBankTargetException;
use App\Services\AI\QuestionBankTargetResolver;
use App\Services\AI\SmartGroupAiClient;
use App\Services\Notifications\InAppNotificationService;
use App\Services\SmartGroupRuleEvaluator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class SmartGroupController extends Controller
{
    public function index(Request $request, InstructorScopeGuard $scopeGuard): JsonResponse
    {
        $this->authorize('preview', MasteryGroup::class);

        $groups = MasteryGroup::query()
            ->where('type', GroupType::SMART->value)
            ->when(
                ! $scopeGuard->isPrivilegedAdmin($request->user()),
                fn ($query) => $query->where('created_by', $request->user()->id),
            )
            ->with(['smartGroupRules', 'smartGroupMemberships.student', 'focusTopic', 'creator'])
            ->withCount('smartGroupMemberships')
            ->latest()
            ->paginate(max(1, min((int) $request->integer('per_page', 15), 100)));

        return $this->success([
            'items' => SmartGroupResource::collection($groups)->resolve(),
            'meta' => [
                'current_page' => $groups->currentPage(),
                'last_page' => $groups->lastPage(),
                'per_page' => $groups->perPage(),
                'total' => $groups->total(),
            ],
        ], 'Smart groups retrieved successfully');
    }

    public function store(
        StoreSmartGroupRequest $request,
        CreateSmartGroup $action,
        MutateSmartGroupMembers $members,
        InstructorScopeGuard $scopeGuard,
        SmartGroupRuleEvaluator $evaluator,
    ): JsonResponse {
        $this->authorize('create', MasteryGroup::class);

        $conditions = $request->validated('conditions');
        $topLevelTopicId = $request->validated('topic_id');
        if ($conditions && $topLevelTopicId) {
            foreach ($conditions as &$condition) {
                if (empty($condition['topic_id'])) {
                    $condition['topic_id'] = $topLevelTopicId;
                }
            }
            unset($condition);
        }

        $ruleDefinition = $conditions
            ? ['operator' => $request->validated('operator'), 'conditions' => $conditions]
            : null;
        $studentIds = $request->validated('students', []);

        $matchedStudentIds = collect();
        if ($ruleDefinition !== null) {
            $scopeStudentIds = $scopeGuard->isPrivilegedAdmin($request->user())
                ? null
                : $scopeGuard->studentIdsInScope($request->user());

            $matchedStudentIds = $evaluator->evaluateDefinition($ruleDefinition, $scopeStudentIds);

            if ($matchedStudentIds->count() < 2) {
                return $this->error('Automatic smart group requires at least 2 matching students.', 422);
            }
        }

        try {
            $group = DB::transaction(function () use ($request, $action, $members, $ruleDefinition, $studentIds, $matchedStudentIds) {
                $group = $action->handle(
                    [
                        'name' => $request->validated('name'),
                        'purpose' => $request->validated('purpose'),
                        'source' => 'instructor',
                        'created_by' => $request->user()->id,
                        'focus_topic_id' => $request->validated('topic_id'),
                        'target_session_ids' => $request->validated('session_ids'),
                    ],
                    $ruleDefinition,
                );

                if ($ruleDefinition !== null) {
                    foreach ($matchedStudentIds as $matchedId) {
                        $group->smartGroupMemberships()->create([
                            'student_id' => $matchedId,
                            'source' => 'ai',
                            'evaluation_id' => null,
                            'matched_at' => now(),
                        ]);
                    }
                } else {
                    foreach ($studentIds as $studentId) {
                        $members->add($group, Student::query()->findOrFail($studentId), (string) $request->user()->id);
                    }
                }

                return $group;
            });
        } catch (RuntimeException $exception) {
            return $this->error($exception->getMessage(), 422);
        }

        app(InAppNotificationService::class)->sendToRoles(
            [RoleEnum::ACADEMIC_ADMINISTRATOR->value],
            'approval',
            'Smart Group needs review',
            "{$group->name} was submitted by {$request->user()->name}.",
            'academic-smart-groups',
            ['groupId' => $group->id],
            $request->user()->id,
        );

        return $this->success(
            SmartGroupResource::make(
                $group->fresh()->load(['smartGroupRules', 'smartGroupMemberships.student', 'focusTopic', 'creator'])
                    ->loadCount('smartGroupMemberships'),
            ),
            'Smart Group submitted for Academic Administrator approval',
            201,
        );
    }

    public function scopeStudents(Request $request, InstructorScopeGuard $scopeGuard): JsonResponse
    {
        $this->authorize('create', MasteryGroup::class);

        $students = Student::query()
            ->whereIn('id', $scopeGuard->studentIdsInScope($request->user()))
            ->orderBy('full_name')
            ->get(['id', 'full_name', 'external_id']);

        return $this->success(['items' => $students], 'Scoped students retrieved successfully');
    }

    public function members(
        MutateSmartGroupMembersRequest $request,
        MasteryGroup $group,
        MutateSmartGroupMembers $action,
    ): JsonResponse {
        $this->authorize('update', $group);

        $student = Student::query()->findOrFail($request->validated('student_id'));
        $verb = $request->validated('action') ?? 'add';

        try {
            $verb === 'remove'
                ? $action->remove($group, $student, (string) $request->user()->id)
                : $action->add($group, $student, (string) $request->user()->id);
        } catch (RuntimeException $exception) {
            return $this->error($exception->getMessage(), 422);
        }

        if ($verb === 'add' && $student->user) {
            app(InAppNotificationService::class)->send(
                $student->user,
                'announcement',
                'Added to a Smart Group',
                "You were added to {$group->name} for targeted learning support.",
                'student-smart-groups',
                ['groupId' => $group->id],
            );
        }

        return $this->success(
            $this->present($group->fresh()),
            $verb === 'remove' ? 'Student removed from Smart Group' : 'Student added to Smart Group',
        );
    }

    public function update(UpdateSmartGroupRequest $request, MasteryGroup $group): JsonResponse
    {
        $this->authorize('update', $group);
        $this->assertEditable($group);

        if ($request->has('name')) {
            $group->name = $request->validated('name');
        }
        if ($request->has('purpose')) {
            $group->purpose = $request->validated('purpose');
        }
        if ($request->has('topic_id')) {
            $group->focus_topic_id = $request->validated('topic_id');
        }
        if ($request->has('session_ids')) {
            $group->target_session_ids = $request->validated('session_ids');
        }

        $group->save();

        return $this->success($this->present($group->fresh()), 'Smart Group updated');
    }

    public function destroy(MasteryGroup $group): JsonResponse
    {
        $this->authorize('delete', $group);
        $this->assertEditable($group);

        $group->delete();

        return $this->success(null, 'Smart Group deleted');
    }

    private function assertEditable(MasteryGroup $group): void
    {
        abort_unless(
            ($group->status?->value ?? $group->status) === GroupStatus::PENDING_APPROVAL->value,
            422,
            'Only groups awaiting approval can be changed.',
        );
    }

    private function present(MasteryGroup $group): SmartGroupResource
    {
        return SmartGroupResource::make(
            $group->load(['smartGroupRules', 'smartGroupMemberships.student', 'focusTopic', 'creator'])
                ->loadCount('smartGroupMemberships'),
        );
    }

    public function show(MasteryGroup $group): JsonResponse
    {
        $this->authorize('view', $group);

        return $this->success(
            SmartGroupResource::make($group->load([
                'smartGroupRules',
                'smartGroupEvaluations',
                'smartGroupMemberships',
            ])),
            'Smart group retrieved successfully'
        );
    }

    public function preview(
        PreviewSmartGroupRequest $request,
        PreviewSmartGroup $action,
        InstructorScopeGuard $scopeGuard,
    ): JsonResponse {
        $this->authorize('preview', MasteryGroup::class);
        $groupId = $request->validated('group_id');
        $scopeStudentIds = $scopeGuard->isPrivilegedAdmin($request->user())
            ? null
            : $scopeGuard->studentIdsInScope($request->user());

        if ($groupId) {
            $group = MasteryGroup::query()->findOrFail($groupId);
            $this->authorize('view', $group);
            $result = $action->handle($group, $scopeStudentIds);
        } else {
            $result = $action->handle([
                'operator' => $request->validated('operator'),
                'conditions' => $request->validated('conditions'),
            ], $scopeStudentIds);
        }

        return $this->success($result, 'Smart group preview generated successfully');
    }

    public function evaluate(
        MasteryGroup $group,
        EvaluateSmartGroup $action,
    ): JsonResponse {
        $this->authorize('evaluate', $group);
        abort_unless($group->status?->value === 'active', 409, 'Only approved Smart Groups can be evaluated.');
        $action->handle($group, 'manual');

        return $this->success([
            'id' => $group->id,
            'matched_count' => $group->smartGroupMemberships()->count(),
        ], 'Smart group evaluated successfully');
    }

    public function generateAi(
        GenerateAiSmartGroupRequest $request,
        SmartGroupAiClient $aiClient,
        CreateSmartGroup $action,
        InstructorScopeGuard $scopeGuard,
    ): JsonResponse {
        $this->authorize('create', MasteryGroup::class);

        $user = $request->user();
        $topicId = $request->validated('topic_id');
        $topic = Topic::findOrFail($topicId);

        // Instructor scope check
        if (! $scopeGuard->isPrivilegedAdmin($user)) {
            $assignedDiplomaIds = AcademicScopeAssignment::where('user_id', $user->id)
                ->pluck('diploma_node_id')
                ->filter()
                ->all();

            if (! empty($assignedDiplomaIds) && $topic->diploma_node_id && ! in_array($topic->diploma_node_id, $assignedDiplomaIds, true)) {
                return $this->error('The selected topic is outside your assigned academic scope.', 403);
            }
        }

        // Build safe, authorized context for AI
        $sessionIds = $request->validated('session_ids', []);
        $moduleId = $request->validated('module_id');

        if (empty($sessionIds)) {
            $sessionIds = $topic->sessionTopics()->pluck('course_session_id')->filter()->map(fn ($id) => (string) $id)->all();
        }

        $groupAim = $request->validated('group_aim')
            ?? $request->validated('purpose')
            ?? "Targeted remediation on {$topic->name}";

        try {
            $target = $this->aiCurriculumTarget($topic, $sessionIds);
        } catch (QuestionBankTargetException $exception) {
            return $this->error($this->unmappedTopicMessage($topic, $exception), 422);
        }

        $blueprintId = $request->validated('exam_id');
        if (! $blueprintId && $topicId) {
            $blueprintId = DB::table('assessment_blueprint_rows')
                ->where('topic_id', $topicId)
                ->latest('created_at')
                ->value('blueprint_id');
        }

        $aiPayload = [
            'assessment_type' => $request->validated('assessment_type') ?? 'Exam',
            'exam_id' => $blueprintId ? (string) $blueprintId : null,
            'module_ids' => $moduleId ? [(string) $moduleId] : $target['module_ids'],
            'session_ids' => $target['session_ids'],
            'group_aim' => $groupAim,
        ];

        // Call FastAPI (stateless pure function, NO tokens)
        $aiResponse = $aiClient->generatePracticeExam($aiPayload);

        if ($aiResponse === null) {
            return $this->error('The AI service is temporarily unavailable. Please try again later.', 502);
        }

        $groupName = $request->validated('name')
            ?? "AI Smart Group - {$topic->name}";

        $ruleDefinition = [
            'operator' => 'AND',
            'conditions' => [
                [
                    'field' => 'attempt_count',
                    'operator' => '>=',
                    'value' => 1,
                    'topic_id' => $topicId,
                ],
            ],
        ];

        // Authoritatively persist inside DB transaction
        $group = DB::transaction(function () use ($request, $action, $groupName, $groupAim, $topicId, $ruleDefinition, $aiResponse) {
            // 1. Create Smart Group (source='ai', status='pending_approval', created_by=instructor)
            $group = $action->handle(
                [
                    'name' => $groupName,
                    'purpose' => $groupAim,
                    'source' => 'ai',
                    'created_by' => $request->user()->id,
                    'focus_topic_id' => $topicId,
                ],
                $ruleDefinition,
            );

            // 2. If AI generated questions, persist them to questions table
            $questions = $aiResponse['questions'] ?? [];

            foreach ($questions as $q) {
                $rawType = strtolower((string) ($q['question_type'] ?? $q['type'] ?? 'single_choice'));
                $type = match ($rawType) {
                    'mcq', 'single_choice' => QuestionType::SINGLE_CHOICE->value,
                    'multiple_response' => QuestionType::MULTIPLE_RESPONSE->value,
                    'true_false' => QuestionType::TRUE_FALSE->value,
                    'code', 'coding' => QuestionType::CODE->value,
                    default => QuestionType::SINGLE_CHOICE->value,
                };

                $rawDiff = strtolower((string) ($q['difficulty'] ?? 'medium'));
                $difficulty = match ($rawDiff) {
                    'easy' => QuestionDifficulty::EASY->value,
                    'hard' => QuestionDifficulty::HARD->value,
                    default => QuestionDifficulty::MEDIUM->value,
                };

                // Canonical-identity migration: question_bank.id is now the
                // one column that can hold this AI-provided identity — see
                // QuestionBankImporter/QuestionBankQuestionMapper, which
                // established the same pattern for the primary Question
                // Bank generation flow. There is no ai_question_id column
                // on question_bank any more.
                $aiQuestionId = $q['ai_question_id'] ?? $q['id'] ?? (string) Str::uuid();
                $answer = $q['correct_answer'] ?? $q['answer'] ?? null;
                $correctAnswer = is_array($answer) ? $answer : ['correct' => $answer];

                Question::updateOrCreate(
                    ['id' => $aiQuestionId],
                    [
                        'topic_id' => $topicId,
                        'content' => $q['question_text'] ?? $q['content'] ?? 'AI Practice Question',
                        'type' => $type,
                        'difficulty' => $difficulty,
                        'options' => $q['options'] ?? null,
                        'correct_answer' => $correctAnswer,
                        'explanation' => $q['explanation'] ?? null,
                        'mark' => isset($q['mark']) ? (float) $q['mark'] : 1.0,
                        'default_points' => isset($q['mark']) ? (float) $q['mark'] : 1.0,
                        'source' => QuestionSource::AI->value,
                        'status' => QuestionStatus::DRAFT->value,
                        'language' => 'en',
                        'created_by' => $request->user()->id,
                    ]
                );
            }

            // 3. Link practice exam to smart group
            $practiceExamId = $aiResponse['practice_exam_id'] ?? (string) Str::uuid();
            SmartGroupPracticeExam::updateOrCreate(
                [
                    'group_id' => $group->id,
                    'practice_exam_id' => (string) $practiceExamId,
                ],
                [
                    'group_aim' => $groupAim,
                    'status' => 'assigned',
                ]
            );

            return $group;
        });

        // Notify academic administrators
        app(InAppNotificationService::class)->sendToRoles(
            [RoleEnum::ACADEMIC_ADMINISTRATOR->value],
            'approval',
            'AI Smart Group needs review',
            "{$group->name} was proposed via AI by {$request->user()->name}.",
            'academic-smart-groups',
            ['groupId' => $group->id],
            $request->user()->id,
        );

        return $this->success(
            SmartGroupResource::make(
                $group->fresh()->load(['smartGroupRules', 'smartGroupMemberships.student', 'focusTopic', 'creator', 'smartGroupPracticeExams'])
                    ->loadCount('smartGroupMemberships'),
            ),
            'Smart Group proposal and practice exam generated successfully and queued for approval',
            201,
        );
    }

    public function generatePracticeExam(
        MasteryGroup $group,
        Request $request,
        SmartGroupAiClient $aiClient,
    ): JsonResponse {
        $this->authorize('update', $group);

        $topic = $group->focusTopic;
        $topicId = $topic?->id;

        if (! $topic) {
            return $this->error('This group has no focus topic, so there is nothing to build a practice exam from.', 422);
        }

        $targetSessionIds = $group->target_session_ids ?? [];
        try {
            $target = $this->aiCurriculumTarget($topic, is_array($targetSessionIds) ? $targetSessionIds : []);
        } catch (QuestionBankTargetException $exception) {
            return $this->error($this->unmappedTopicMessage($topic, $exception), 422);
        }

        $blueprintId = $request->input('exam_id') ?? $request->input('blueprint_id');
        if (! $blueprintId && $topicId) {
            $blueprintId = DB::table('assessment_blueprint_rows')
                ->where('topic_id', $topicId)
                ->latest('created_at')
                ->value('blueprint_id');
        }

        $aiPayload = [
            'assessment_type' => $request->input('assessment_type', 'Exam'),
            'exam_id' => $blueprintId ? (string) $blueprintId : null,
            'module_ids' => $target['module_ids'],
            'session_ids' => $target['session_ids'],
            'group_aim' => $group->purpose ?? 'Remediation practice exam',
            'group_id' => (string) $group->id,
        ];

        $aiResponse = $aiClient->generatePracticeExam($aiPayload);
        if ($aiResponse === null) {
            return $this->error('The AI service is temporarily unavailable.', 502);
        }

        $rawQuestions = $aiResponse['questions'] ?? [];
        $bannedKeywords = [
            'assessment type', 'session run id', 'group aim', 'sequence #',
            'learning session', 'which session has sequence', 'which session id corresponds',
            'performance on exam',
        ];

        $questions = array_filter($rawQuestions, function ($q) use ($bannedKeywords) {
            $text = strtolower($q['question_text'] ?? $q['content'] ?? '');
            foreach ($bannedKeywords as $keyword) {
                if (str_contains($text, $keyword)) {
                    return false;
                }
            }
            return true;
        });

        $importedQuestions = [];

        $assessmentId = null;

        DB::transaction(function () use ($request, $group, $topic, $topicId, $aiResponse, $questions, &$importedQuestions, &$assessmentId) {
            foreach ($questions as $q) {
                $rawType = strtolower((string) ($q['question_type'] ?? $q['type'] ?? 'single_choice'));
                $type = match ($rawType) {
                    'mcq', 'single_choice' => QuestionType::SINGLE_CHOICE->value,
                    'multiple_response' => QuestionType::MULTIPLE_RESPONSE->value,
                    'true_false' => QuestionType::TRUE_FALSE->value,
                    'code', 'coding' => QuestionType::CODE->value,
                    default => QuestionType::SINGLE_CHOICE->value,
                };

                $rawDiff = strtolower((string) ($q['difficulty'] ?? 'medium'));
                $difficulty = match ($rawDiff) {
                    'easy' => QuestionDifficulty::EASY->value,
                    'hard' => QuestionDifficulty::HARD->value,
                    default => QuestionDifficulty::MEDIUM->value,
                };

                // Canonical-identity migration: same as generateAi() above —
                // question_bank.id is the only column available for this
                // AI-provided identity now.
                $aiQuestionId = $q['ai_question_id'] ?? $q['id'] ?? (string) Str::uuid();
                $answer = $q['correct_answer'] ?? $q['answer'] ?? null;
                $correctAnswer = is_array($answer) ? $answer : ['correct' => $answer];

                $question = Question::updateOrCreate(
                    ['id' => $aiQuestionId],
                    [
                        'topic_id' => $topicId,
                        'content' => $q['question_text'] ?? $q['content'] ?? 'AI Practice Question',
                        'type' => $type,
                        'difficulty' => $difficulty,
                        'options' => $q['options'] ?? null,
                        'correct_answer' => $correctAnswer,
                        'explanation' => $q['explanation'] ?? null,
                        'mark' => isset($q['mark']) ? (float) $q['mark'] : 1.0,
                        'default_points' => isset($q['mark']) ? (float) $q['mark'] : 1.0,
                        'source' => QuestionSource::AI->value,
                        'status' => QuestionStatus::DRAFT->value,
                        'language' => 'en',
                        'created_by' => $request->user()->id,
                    ]
                );

                $importedQuestions[] = [
                    'id' => $question->id,
                    // Response-shape stability: this key is kept, only its
                    // source changed — question_bank.id IS the AI identity
                    // now, there is no separate ai_question_id column.
                    'ai_question_id' => $question->id,
                    'content' => $question->content,
                    'type' => $question->type?->value ?? $question->type,
                    'difficulty' => $question->difficulty?->value ?? $question->difficulty,
                ];
            }

            $practiceExamId = $aiResponse['practice_exam_id'] ?? (string) Str::uuid();
            $exam = SmartGroupPracticeExam::updateOrCreate(
                [
                    'group_id' => $group->id,
                    'practice_exam_id' => (string) $practiceExamId,
                ],
                [
                    'group_aim' => $group->purpose ?? 'Remediation practice exam',
                    'status' => 'assigned',
                ]
            );

            // Attach the paper. The student's view reads its questions through
            // this pivot, so an exam row on its own is handed to the group with
            // nothing in it. Re-generating replaces the paper rather than
            // appending to it, matching AiPracticeExamController.
            $exam->questions()->sync(
                collect($importedQuestions)
                    ->values()
                    ->mapWithKeys(fn (array $question, int $index) => [
                        $question['id'] => ['position' => $index],
                    ])
                    ->all()
            );

            // The paper the group actually sits. Named for what it remediates,
            // so a student looking at their assessments can tell which group
            // and topic it came from.
            $practiceAssessment = app(PublishPracticeAssessment::class)->handle(
                title: "Smart Group — {$topic->name}",
                questions: Question::query()->whereIn('id', array_column($importedQuestions, 'id'))->get(),
                group: $group,
                createdBy: $request->user()->id,
            );

            $exam->forceFill(['assessment_id' => $practiceAssessment?->id])->save();
            $assessmentId = $practiceAssessment?->id;
        });

        return $this->success([
            'group_id' => $group->id,
            'assessment_id' => $assessmentId ?? null,
            'imported_count' => count($importedQuestions),
            'questions' => $importedQuestions,
        ], 'Practice exam generated and assigned to Smart Group', 201);
    }

    /**
     * The ids the AI service stores its curriculum under, for a Laravel topic.
     *
     * The service reads `modules`, `sessions_chatbot` and `documents`, which the
     * ChatBot writes during ingestion under its own keys — module 1, session
     * "1_1".
     *
     * Maps requested session UUIDs to Chatbot session IDs.
     * If no specific sessions are requested, or none match, falls back to all
     * sessions of the module in sessions_chatbot.
     *
     * @param  list<string>  $requestedSessionUuids
     * @return array{module_ids: list<string>, session_ids: list<string>}
     *
     * @throws QuestionBankTargetException
     */
    private function aiCurriculumTarget(Topic $topic, array $requestedSessionUuids = []): array
    {
        $target = app(QuestionBankTargetResolver::class)->forTopic($topic);
        $moduleId = (int) $target->moduleId;

        $allModuleSessionIds = DB::table('sessions_chatbot')
            ->where('module_id', $moduleId)
            ->orderBy('session_id')
            ->pluck('session_id')
            ->map(fn ($id) => (string) $id)
            ->all();

        $sessionIds = [];

        if (! empty($requestedSessionUuids)) {
            $sessions = CourseSession::query()
                ->whereIn('id', $requestedSessionUuids)
                ->get();

            foreach ($sessions as $cs) {
                $cid = $cs->chatbot_session_id ?? "{$moduleId}_{$cs->sequence}";
                if (in_array((string) $cid, $allModuleSessionIds, true)) {
                    $sessionIds[] = (string) $cid;
                }
            }

            foreach ($requestedSessionUuids as $rawId) {
                if (is_string($rawId) && in_array($rawId, $allModuleSessionIds, true)) {
                    $sessionIds[] = $rawId;
                }
            }
        }

        if (empty($sessionIds)) {
            $sessionIds = $target->sessionIds !== [] ? $target->sessionIds : $allModuleSessionIds;
        }

        return [
            'module_ids' => [$target->moduleId],
            'session_ids' => array_values(array_unique($sessionIds)),
        ];
    }

    private function unmappedTopicMessage(Topic $topic, QuestionBankTargetException $exception): string
    {
        return "\"{$topic->name}\" has no indexed AI material to build questions from"
            .' — upload and index the material for it first.'
            ." ({$exception->getMessage()})";
    }
}
