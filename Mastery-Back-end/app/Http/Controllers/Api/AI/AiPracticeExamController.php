<?php

namespace App\Http\Controllers\Api\AI;

use App\Enums\QuestionDifficulty;
use App\Enums\QuestionSource;
use App\Enums\QuestionStatus;
use App\Enums\QuestionType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\AI\StoreAiPracticeExamRequest;
use App\Models\Question;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

class AiPracticeExamController extends Controller
{
    public function store(StoreAiPracticeExamRequest $request): JsonResponse
    {
        $questionsData = $request->validated('questions', []);
        $imported = [];
        // Kept in the order received so the paper can be rebuilt as it was sent.
        $importedIds = [];

        foreach ($questionsData as $q) {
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

            $aiQuestionId = $q['ai_question_id'] ?? $q['id'] ?? (string) Str::uuid();
            $answer = $q['correct_answer'] ?? $q['answer'] ?? null;
            $correctAnswer = is_array($answer) ? $answer : ['correct' => $answer];

            $rawTopicId = $q['topic_id'] ?? null;
            $topicId = null;
            if ($rawTopicId) {
                if (Str::isUuid($rawTopicId) && \App\Models\Topic::where('id', $rawTopicId)->exists()) {
                    $topicId = $rawTopicId;
                } else {
                    return $this->error("The topic_id '{$rawTopicId}' does not exist.", 422);
                }
            }

            $question = Question::updateOrCreate(
                ['ai_question_id' => $aiQuestionId],
                [
                    'topic_id' => $topicId,
                    'content' => $q['question_text'],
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
                    'created_by' => $request->user()?->id,
                ]
            );

            $importedIds[] = $question->id;

            $imported[] = [
                'id' => $question->id,
                'ai_question_id' => $question->ai_question_id,
                'topic_id' => $question->topic_id,
                'content' => $question->content,
                'type' => $question->type?->value ?? $question->type,
                'difficulty' => $question->difficulty?->value ?? $question->difficulty,
                'status' => $question->status?->value ?? $question->status,
            ];
        }

        $groupId = $request->validated('group_id');
        $practiceExamId = $request->validated('practice_exam_id') ?? $request->validated('exam_id');
        if ($groupId && $practiceExamId) {
            $exam = \App\Models\SmartGroupPracticeExam::updateOrCreate(
                [
                    'group_id' => $groupId,
                    'practice_exam_id' => (string) $practiceExamId,
                ],
                [
                    'group_aim' => $request->validated('group_aim'),
                    'status' => 'assigned',
                ]
            );

            // Attach the paper. Without this the exam row records only that
            // some exam was assigned, and the questions it was sent with can
            // never be found again. Re-posting the same exam replaces the
            // paper rather than appending to it.
            $exam->questions()->sync(
                collect($importedIds)
                    ->values()
                    ->mapWithKeys(fn (string $id, int $index) => [$id => ['position' => $index]])
                    ->all()
            );
        }

        return $this->success([
            'imported_count' => count($imported),
            'questions' => $imported,
        ], 'Practice exam questions imported successfully', 201);
    }
}
