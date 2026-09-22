<?php

namespace App\Http\Controllers\Api\Student;

use App\Enums\GroupStatus;
use App\Enums\GroupType;
use App\Http\Controllers\Controller;
use App\Models\Question;
use App\Models\SmartGroupMembership;
use App\Models\SmartGroupPracticeExam;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The practice papers an AI proposed for a Smart Group, read by the students
 * in it.
 *
 * Authorisation here is membership, not the question bank: the AI import
 * leaves its questions as drafts, so Question::eligibleForPractice() excludes
 * them and the general practice endpoints will never serve them. A question is
 * shown because the exam carrying it was assigned to an active group this
 * student belongs to — nothing weaker, and nothing about the question itself.
 */
class SmartGroupPracticeExamController extends Controller
{
    use ResolvesStudentProfile;

    /**
     * Every practice exam assigned to a group the student is currently in.
     */
    public function index(Request $request): JsonResponse
    {
        $student = $this->studentFor($request);

        $exams = SmartGroupPracticeExam::query()
            ->whereIn('group_id', $this->activeGroupIds($student->id))
            ->withCount('questions')
            ->with('group:id,name,focus_topic_id', 'group.focusTopic:id,name')
            ->latest('assigned_at')
            ->get()
            ->map(fn (SmartGroupPracticeExam $exam) => [
                'id' => $exam->id,
                'practice_exam_id' => $exam->practice_exam_id,
                'aim' => $exam->group_aim,
                'status' => $exam->status,
                'assigned_at' => $exam->assigned_at?->toISOString(),
                'questions_count' => (int) $exam->questions_count,
                'group' => [
                    'id' => $exam->group?->id,
                    'name' => $exam->group?->name,
                    'topic' => $exam->group?->focusTopic?->name,
                ],
            ]);

        return $this->success(['items' => $exams], 'Smart Group practice exams retrieved successfully');
    }

    /**
     * The paper. The correct answer is never part of it — see reveal().
     */
    public function show(Request $request, SmartGroupPracticeExam $practiceExam): JsonResponse
    {
        $this->assertStudentMayOpen($request, $practiceExam);

        $questions = $practiceExam->questions()
            ->with('topic:id,name')
            ->get()
            ->map(fn (Question $question) => $this->present($question));

        return $this->success([
            'id' => $practiceExam->id,
            'aim' => $practiceExam->group_aim,
            'status' => $practiceExam->status,
            'questions' => $questions,
        ], 'Smart Group practice exam retrieved successfully');
    }

    /**
     * The correct option and its explanation, for one question of this paper.
     */
    public function reveal(Request $request, SmartGroupPracticeExam $practiceExam, Question $question): JsonResponse
    {
        $this->assertStudentMayOpen($request, $practiceExam);

        $onPaper = $practiceExam->questions()->whereKey($question->id)->first();
        abort_unless($onPaper, 404);

        $correct = $onPaper->correct_answer['correct'] ?? null;

        return $this->success([
            'id' => $onPaper->id,
            'answer' => array_search($correct, $onPaper->options ?? [], true),
            'explanation' => $onPaper->explanation,
        ], 'Practice answer revealed successfully');
    }

    /**
     * 404 rather than 403: a student who is not in the group should not learn
     * that this exam exists.
     */
    private function assertStudentMayOpen(Request $request, SmartGroupPracticeExam $exam): void
    {
        $student = $this->studentFor($request);

        abort_unless(
            in_array($exam->group_id, $this->activeGroupIds($student->id), true),
            404,
        );
    }

    /** @return array<int, string> */
    private function activeGroupIds(string $studentId): array
    {
        return SmartGroupMembership::query()
            ->where('student_id', $studentId)
            ->whereHas('group', fn ($query) => $query
                ->where('type', GroupType::SMART->value)
                ->where('status', GroupStatus::ACTIVE->value))
            ->pluck('group_id')
            ->map(fn ($id) => (string) $id)
            ->all();
    }

    /** @return array<string, mixed> */
    private function present(Question $question): array
    {
        return [
            'id' => $question->id,
            'question' => $question->content,
            'options' => $question->options ?? [],
            'level' => ucfirst($question->difficulty?->value ?? 'medium'),
            'topic' => $question->topic?->name,
            'mark' => (float) ($question->mark ?? 1),
            // Said plainly on every item: this paper never counts for a grade.
            'practice_only' => true,
            'label' => 'Smart Group practice · not graded',
        ];
    }
}
