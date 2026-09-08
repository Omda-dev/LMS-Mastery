<?php

namespace App\Http\Controllers\Api;

use App\Enums\QuestionStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Question\StoreQuestionRequest;
use App\Http\Requests\Api\Question\UpdateQuestionRequest;
use App\Http\Resources\QuestionResource;
use App\Models\Question;
use App\Enums\RoleEnum;
use App\Services\Notifications\InAppNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class QuestionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Question::class);

        $questions = Question::query()
            ->with(['topic', 'creator', 'reviewer'])
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->string('status')->value()))
            ->when(! $request->filled('status'), fn ($query) => $query->where('status', '!=', QuestionStatus::ARCHIVED->value))
            ->when($request->filled('topic_id'), fn ($query) => $query->where('topic_id', $request->string('topic_id')->value()))
            ->latest()
            ->get();

        return $this->success([
            'items' => QuestionResource::collection($questions),
            'counts' => $this->statusCounts(),
        ], 'Question bank retrieved successfully');
    }

    public function store(StoreQuestionRequest $request): JsonResponse
    {
        Gate::authorize('create', Question::class);

        $question = DB::transaction(function () use ($request) {
            $validated = $request->validated();
            $answer = $validated['answer'];

            return Question::create([
                'created_by' => $request->user()->id,
                'topic_id' => $validated['topic_id'],
                'type' => $validated['type'],
                'difficulty' => $validated['difficulty'],
                'language' => $validated['language'],
                'source' => $validated['source'],
                'generation_brief' => $validated['generation_brief'] ?? null,
                'content' => trim($validated['text']),
                'options' => $answer['options'] ?? null,
                'correct_answer' => collect($answer)->except('options')->all(),
                'explanation' => $validated['explanation'] ?? null,
                'default_points' => $validated['marks'],
                'status' => QuestionStatus::DRAFT,
            ]);
        });

        return $this->success(
            QuestionResource::make($question->load(['topic', 'creator', 'reviewer'])),
            'Question created as Draft',
            201
        );
    }

    public function update(UpdateQuestionRequest $request, Question $question): JsonResponse
    {
        Gate::authorize('update', $question);

        $validated = $request->validated();
        $answer = $validated['answer'];
        $question->update([
            'topic_id' => $validated['topic_id'],
            'type' => $validated['type'],
            'difficulty' => $validated['difficulty'],
            'language' => $validated['language'],
            'content' => trim($validated['text']),
            'options' => $answer['options'] ?? null,
            'correct_answer' => collect($answer)->except('options')->all(),
            'explanation' => $validated['explanation'] ?? null,
            'default_points' => $validated['marks'],
        ]);

        app(InAppNotificationService::class)->sendToRoles(
            [RoleEnum::CONTENT_REVIEWER->value, RoleEnum::ACADEMIC_ADMINISTRATOR->value],
            'approval',
            'Question needs review',
            "{$question->content} was submitted for review.",
            'question-review',
            ['questionId' => $question->id],
            $question->created_by,
        );

        return $this->success(
            QuestionResource::make($question->fresh()->load(['topic', 'creator', 'reviewer'])),
            'Question updated successfully'
        );
    }

    public function destroy(Question $question): JsonResponse
    {
        Gate::authorize('delete', $question);

        $question->update([
            'status' => QuestionStatus::ARCHIVED,
            'reviewed_by' => request()->user()->id,
            'reviewed_at' => now(),
        ]);

        return $this->success(
            QuestionResource::make($question->fresh()->load(['topic', 'creator', 'reviewer'])),
            'Question archived successfully'
        );
    }

    public function submitForReview(Question $question): JsonResponse
    {
        Gate::authorize('submitForReview', $question);

        $question->update([
            'status' => QuestionStatus::IN_REVIEW,
            'reviewed_by' => null,
            'reviewed_at' => null,
            'rejection_reason' => null,
        ]);

        return $this->success(
            QuestionResource::make($question->fresh()->load(['topic', 'creator', 'reviewer'])),
            'Question submitted for review'
        );
    }

    private function statusCounts(): array
    {
        $counts = Question::query()
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        return [
            'total' => (int) $counts->sum(),
            'draft' => (int) ($counts[QuestionStatus::DRAFT->value] ?? 0),
            'inReview' => (int) ($counts[QuestionStatus::IN_REVIEW->value] ?? 0),
            'approved' => (int) ($counts[QuestionStatus::APPROVED->value] ?? 0),
            'rejected' => (int) ($counts[QuestionStatus::REJECTED->value] ?? 0),
            'retired' => (int) ($counts[QuestionStatus::RETIRED->value] ?? 0),
        ];
    }
}
