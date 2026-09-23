<?php

namespace App\Http\Controllers\Api\Student;

use App\Enums\GroupStatus;
use App\Enums\QuestionSource;
use App\Enums\QuestionStatus;
use App\Enums\QuestionType;
use App\Http\Controllers\Controller;
use App\Models\DailyPlan;
use App\Models\MasteryGroup;
use App\Models\Question;
use App\Models\SmartGroupPracticeExam;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class PracticeQuestionController extends Controller
{
    /**
     * Integration-audit Step 5: the correct answer/option index MUST NOT
     * appear here — this list is what renders the question before the
     * student has attempted it. See reveal() below for the only place the
     * correct index is ever returned, and only for a question already
     * eligible for practice.
     */
    public function index(Request $request): JsonResponse
    {
        // Practice reached from a Smart Group is meant to be about that group's
        // topic. The parameter was being sent and silently ignored, so a student
        // sent to practise algebra was handed the newest questions from every
        // topic instead. An unknown topic filters to nothing rather than
        // quietly widening back to everything — an empty player is honest,
        // a full one about the wrong subject is not.
        $topicId = $request->query('topic_id');

        $questions = $this->practiceQuery()
            ->when($topicId, fn (Builder $query) => $query->where('topic_id', $topicId))
            ->latest()
            ->limit(30)
            ->get();

        // Questions the AI generated for this student's own plan or Smart Groups come first.
        // They are drafts, which the bank-wide rules above rightly refuse, so
        // they are reached through their assignment to the plan or group instead.
        $planQuestions = $this->planAssignedQuestions($request);
        $groupQuestions = $this->smartGroupAssignedQuestions($request);
        $allSpecial = $planQuestions->concat($groupQuestions->reject(fn ($q) => $planQuestions->contains('id', $q->id)));

        $presented = $allSpecial
            ->concat($questions->reject(fn (Question $q) => $allSpecial->contains('id', $q->id)))
            ->map(fn (Question $question) => $this->present($question))
            ->values();

        return $this->success($presented, 'Practice questions retrieved successfully');
    }

    /**
     * The AI-generated practice set attached to one of this student's own
     * plans. An unknown or someone else's plan simply contributes nothing.
     *
     * @return \Illuminate\Support\Collection<int, Question>
     */
    private function planAssignedQuestions(Request $request): Collection
    {
        $planId = $request->query('plan_id');
        if (! $planId) {
            return collect();
        }

        $student = $request->user()?->resolveStudentProfile();
        if (! $student) {
            return collect();
        }

        $plan = DailyPlan::query()
            ->where('id', $planId)
            ->where('student_id', $student->id)
            ->first();

        if (! $plan) {
            return collect();
        }

        $topicId = $request->query('topic_id');

        return $plan->practiceQuestions()
            ->where('question_bank.type', QuestionType::SINGLE_CHOICE->value)
            ->whereNotNull('question_bank.question_text')
            ->where('question_bank.question_text', '!=', '')
            ->whereNotNull('question_bank.options')
            // A plan item sends its own topic; when it does, the set is narrowed
            // to it rather than showing the whole day's practice at once.
            ->when($topicId, fn (Builder $query) => $query->where(
                fn (Builder $q) => $q->where('question_bank.topic_id', $topicId)->orWhereNull('question_bank.topic_id'),
            ))
            ->with('topic:id,name')
            ->limit(30)
            ->get();
    }

    /**
     * Integration-audit Step 5: reveals the correct option index for exactly
     * one practice question, wiring PracticePlayer.jsx's existing "Save &
     * check" reveal action (previously computed client-side from the
     * leaked `answer` field in index() above) to a real, gated request. The
     * same eligibility scope as index() applies, so this cannot be used to
     * fish for the answer of a question that was never offered for practice
     * in the first place.
     */
    public function reveal(Request $request, Question $question): JsonResponse
    {
        $eligible = $this->practiceQuery()->whereKey($question->id)->first()
            // Or a draft the AI generated for one of this student's own plans or Smart Groups:
            // index() can now serve those, so reveal has to recognise them too,
            // or checking an answer on one would 404.
            ?? $this->planAssignedQuestions($request)->firstWhere('id', $question->id)
            ?? $this->smartGroupAssignedQuestions($request)->firstWhere('id', $question->id);

        abort_unless($eligible, 404);

        $correct = $eligible->correct_answer['correct'] ?? null;

        return $this->success([
            'id' => $eligible->id,
            'answer' => array_search($correct, $eligible->options ?? [], true),
            'explanation' => $eligible->explanation,
        ], 'Practice answer revealed successfully');
    }

    /**
     * Practice questions attached to one of this student's active Smart Groups.
     *
     * @return \Illuminate\Support\Collection<int, Question>
     */
    private function smartGroupAssignedQuestions(Request $request): Collection
    {
        $student = $request->user()?->resolveStudentProfile();
        if (! $student) {
            return collect();
        }

        $groupId = $request->query('group_id');
        $topicId = $request->query('topic_id');

        $groupQuery = MasteryGroup::query()
            ->whereHas('smartGroupMemberships', fn ($q) => $q->where('student_id', $student->id))
            ->where('status', GroupStatus::ACTIVE->value);

        if ($groupId) {
            $groupQuery->where('id', $groupId);
        } elseif ($topicId) {
            $groupQuery->where('focus_topic_id', $topicId);
        }

        $activeGroupIds = $groupQuery->pluck('id');
        if ($activeGroupIds->isEmpty()) {
            return collect();
        }

        $exams = SmartGroupPracticeExam::query()
            ->whereIn('group_id', $activeGroupIds)
            ->with(['questions' => fn ($q) => $q->where('question_bank.type', QuestionType::SINGLE_CHOICE->value)
                ->whereNotNull('question_bank.question_text')
                ->where('question_bank.question_text', '!=', '')
                ->whereNotNull('question_bank.options')
                ->when($topicId, fn ($tq) => $tq->where(
                    fn ($sub) => $sub->where('question_bank.topic_id', $topicId)->orWhereNull('question_bank.topic_id')
                ))
                ->with('topic:id,name')
            ])
            ->get();

        return $exams->flatMap(fn ($e) => $e->questions)->unique('id')->values();
    }

    private function practiceQuery(): Builder
    {
        return Question::query()
            ->eligibleForPractice()
            ->where('type', QuestionType::SINGLE_CHOICE->value)
            ->whereNotNull('question_text')
            ->where('question_text', '!=', '')
            ->whereNotNull('options')
            ->with('topic:id,name');
    }

    /** @return array<string, mixed> */
    private function present(Question $question): array
    {
        return [
            'id' => $question->id,
            'question' => $question->content,
            'options' => $question->options ?? [],
            'level' => ucfirst($question->difficulty?->value ?? (string) $question->difficulty),
            'topic' => $question->topic?->name,
            'source' => $question->source?->value ?? (string) $question->source,
            'practice_only' => $question->source === QuestionSource::AI
                && $question->status !== QuestionStatus::APPROVED,
            'label' => $question->source === QuestionSource::AI
                && $question->status !== QuestionStatus::APPROVED
                    ? 'AI-generated practice item · not graded'
                    : 'Practice item · not graded',
        ];
    }
}
