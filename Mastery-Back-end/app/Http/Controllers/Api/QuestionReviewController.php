<?php

namespace App\Http\Controllers\Api;

use App\Enums\QuestionStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Question\ReviewQuestionRequest;
use App\Http\Resources\QuestionResource;
use App\Models\Question;
use App\Services\Notifications\InAppNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class QuestionReviewController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Question::class);

        $status = $request->string('status', QuestionStatus::IN_REVIEW->value)->value();
        abort_unless(in_array($status, QuestionStatus::values(), true), 422, 'Invalid review status.');

        $items = Question::query()
            ->where('status', $status)
            ->with(['topic', 'creator', 'reviewer'])
            ->oldest()
            ->get();

        $counts = Question::query()
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        return $this->success([
            'items' => QuestionResource::collection($items),
            'counts' => [
                'inReview' => (int) ($counts[QuestionStatus::IN_REVIEW->value] ?? 0),
                'approved' => (int) ($counts[QuestionStatus::APPROVED->value] ?? 0),
                'rejected' => (int) ($counts[QuestionStatus::REJECTED->value] ?? 0),
                'retired' => (int) ($counts[QuestionStatus::RETIRED->value] ?? 0),
                'archived' => (int) ($counts[QuestionStatus::ARCHIVED->value] ?? 0),
            ],
        ], 'Review queue retrieved successfully');
    }

    public function decide(ReviewQuestionRequest $request, Question $question): JsonResponse
    {
        Gate::authorize('review', $question);

        $question = DB::transaction(function () use ($request, $question) {
            $locked = Question::query()->lockForUpdate()->findOrFail($question->id);
            abort_unless($locked->status === QuestionStatus::IN_REVIEW, 409, 'Question is no longer In review.');

            $approved = $request->string('decision')->value() === 'approve';
            $locked->update([
                'status' => $approved ? QuestionStatus::APPROVED : QuestionStatus::REJECTED,
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
                'rejection_reason' => $approved ? null : $request->string('reason')->trim()->value(),
            ]);

            return $locked;
        });

        if ($question->creator) {
            app(InAppNotificationService::class)->send(
                $question->creator,
                'approval',
                $question->status === QuestionStatus::APPROVED ? 'Question approved' : 'Question rejected',
                $question->status === QuestionStatus::APPROVED
                    ? 'Your question is now eligible for approved assessment assembly.'
                    : 'Your question needs changes before it can be reviewed again.'.($question->rejection_reason ? " Reason: {$question->rejection_reason}" : ''),
                'question-bank',
                ['questionId' => $question->id],
            );
        }

        return $this->success(
            QuestionResource::make($question->load(['topic', 'creator', 'reviewer'])),
            $question->status === QuestionStatus::APPROVED ? 'Question approved' : 'Question rejected'
        );
    }

    public function reopen(Request $request, Question $question): JsonResponse
    {
        Gate::authorize('reopen', $question);

        $question->update([
            'status' => QuestionStatus::IN_REVIEW,
            'reviewed_by' => null,
            'reviewed_at' => null,
            'rejection_reason' => null,
        ]);

        if ($question->creator) {
            app(InAppNotificationService::class)->send(
                $question->creator,
                'approval',
                'Question returned to review',
                'A reviewer moved your question back to the In review queue.',
                'question-bank',
                ['questionId' => $question->id],
            );
        }

        return $this->success(
            QuestionResource::make($question->fresh()->load(['topic', 'creator', 'reviewer'])),
            'Question returned to review'
        );
    }
}
