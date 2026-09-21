<?php

namespace App\Http\Controllers\Api\Student;

use App\Enums\QuestionSource;
use App\Enums\QuestionStatus;
use App\Enums\QuestionType;
use App\Http\Controllers\Controller;
use App\Models\Question;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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
            ->get()
            ->map(fn (Question $question) => $this->present($question));

        return $this->success($questions, 'Practice questions retrieved successfully');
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
    public function reveal(Question $question): JsonResponse
    {
        $eligible = $this->practiceQuery()->whereKey($question->id)->first();
        abort_unless($eligible, 404);

        $correct = $eligible->correct_answer['correct'] ?? null;

        return $this->success([
            'id' => $eligible->id,
            'answer' => array_search($correct, $eligible->options ?? [], true),
            'explanation' => $eligible->explanation,
        ], 'Practice answer revealed successfully');
    }

    private function practiceQuery(): Builder
    {
        return Question::query()
            ->eligibleForPractice()
            ->where('type', QuestionType::SINGLE_CHOICE->value)
            ->whereNotNull('content')
            ->where('content', '!=', '')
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
            'level' => ucfirst($question->difficulty->value),
            'topic' => $question->topic?->name,
            'source' => $question->source->value,
            'practice_only' => $question->source === QuestionSource::AI
                && $question->status !== QuestionStatus::APPROVED,
            'label' => $question->source === QuestionSource::AI
                && $question->status !== QuestionStatus::APPROVED
                    ? 'AI-generated practice item · not graded'
                    : 'Practice item · not graded',
        ];
    }
}
