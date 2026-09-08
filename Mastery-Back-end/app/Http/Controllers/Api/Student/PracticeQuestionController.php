<?php

namespace App\Http\Controllers\Api\Student;

use App\Enums\QuestionSource;
use App\Enums\QuestionStatus;
use App\Enums\QuestionType;
use App\Http\Controllers\Controller;
use App\Models\Question;
use Illuminate\Http\JsonResponse;

class PracticeQuestionController extends Controller
{
    public function index(): JsonResponse
    {
        $questions = Question::query()
            ->eligibleForPractice()
            ->where('type', QuestionType::SINGLE_CHOICE->value)
            ->with('topic:id,name')
            ->latest()
            ->limit(30)
            ->get()
            ->map(function (Question $question) {
                $correct = $question->correct_answer['correct'] ?? null;

                return [
                    'id' => $question->id,
                    'question' => $question->content,
                    'options' => $question->options ?? [],
                    'answer' => array_search($correct, $question->options ?? [], true),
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
            });

        return $this->success($questions, 'Practice questions retrieved successfully');
    }
}
