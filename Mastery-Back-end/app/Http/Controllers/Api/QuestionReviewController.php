<?php

namespace App\Http\Controllers\Api;

use App\Enums\QuestionReviewAction;
use App\Enums\QuestionStatus;
use App\Enums\RoleEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Question\BulkReviewQuestionsRequest;
use App\Http\Requests\Api\Question\ReviewQuestionRequest;
use App\Http\Resources\QuestionResource;
use App\Models\Question;
use App\Services\Notifications\InAppNotificationService;
use App\Services\Question\QuestionAuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class QuestionReviewController extends Controller
{
    /**
     * Integration-audit Step 9: server-side pagination, same pattern
     * QuestionController::index() already established (per_page clamped
     * 1-100, default 20, `?per_page=`/`?page=`) — the review queue was
     * previously a single unbounded ->get(). `counts` stays a global,
     * page-independent aggregate across every status, unaffected by
     * pagination or the current status filter.
     */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Question::class);

        $status = $request->string('status', QuestionStatus::IN_REVIEW->value)->value();
        // Product requirement: Archived questions are excluded from the
        // Question Review workflow entirely — QuestionStatus::ARCHIVED stays
        // a real, valid status everywhere else (Question Bank, the model,
        // the database); this queue simply never accepts it as a filter.
        abort_unless(
            $status !== QuestionStatus::ARCHIVED->value && in_array($status, QuestionStatus::values(), true),
            422,
            'Invalid review status.'
        );

        $perPage = max(1, min((int) $request->integer('per_page', 20), 100));

        $user = $request->user();
        $isInstructorOnly = $user->hasRole(RoleEnum::INSTRUCTOR->value)
            && ! $user->hasAnyRole([
                RoleEnum::CONTENT_REVIEWER->value,
                RoleEnum::ACADEMIC_ADMINISTRATOR->value,
            ]);

        $questions = Question::query()
            ->where('status', $status)
            ->when($isInstructorOnly, fn ($query) => $query->where('created_by', (string) $user->id))
            // latestAiEdit.reviewer: editor-metadata (product intent §5) —
            // one extra "latest of many" query for the whole page, not N+1
            // per row.
            ->with(['topic', 'creator', 'reviewer', 'latestAiEdit.reviewer'])
            ->oldest()
            ->paginate($perPage);

        $counts = Question::query()
            ->when($isInstructorOnly, fn ($query) => $query->where('created_by', (string) $user->id))
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        return $this->success([
            'items' => QuestionResource::collection($questions)->resolve(),
            'meta' => [
                'current_page' => $questions->currentPage(),
                'last_page' => $questions->lastPage(),
                'per_page' => $questions->perPage(),
                'total' => $questions->total(),
            ],
            'counts' => [
                'draft' => (int) ($counts[QuestionStatus::DRAFT->value] ?? 0),
                'inReview' => (int) ($counts[QuestionStatus::IN_REVIEW->value] ?? 0),
                'approved' => (int) ($counts[QuestionStatus::APPROVED->value] ?? 0),
                'rejected' => (int) ($counts[QuestionStatus::REJECTED->value] ?? 0),
                'retired' => (int) ($counts[QuestionStatus::RETIRED->value] ?? 0),
                'archived' => (int) ($counts[QuestionStatus::ARCHIVED->value] ?? 0),
            ],
        ], 'Review queue retrieved successfully');
    }

    public function decide(ReviewQuestionRequest $request, Question $question, QuestionAuditLogger $logger): JsonResponse
    {
        Gate::authorize('review', $question);

        $question = DB::transaction(function () use ($request, $question, $logger) {
            $locked = Question::query()->lockForUpdate()->findOrFail($question->id);
            abort_unless($locked->status === QuestionStatus::IN_REVIEW, 409, 'Question is no longer In review.');

            $previousStatus = $locked->status;
            $approved = $request->string('decision')->value() === 'approve';
            $reason = $approved ? null : $request->string('reason')->trim()->value();
            $locked->update([
                'status' => $approved ? QuestionStatus::APPROVED : QuestionStatus::REJECTED,
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
                'rejection_reason' => $reason,
            ]);

            // Integration-audit Step 10: durable review history — previously
            // only retire/bulk-retire wrote a QuestionReview row.
            $logger->log(
                $locked,
                $request->user(),
                $approved ? QuestionReviewAction::APPROVED : QuestionReviewAction::REJECTED,
                $previousStatus,
                $locked->status,
                $reason,
            );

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
            QuestionResource::make($question->load(['topic', 'creator', 'reviewer', 'latestAiEdit.reviewer'])),
            $question->status === QuestionStatus::APPROVED ? 'Question approved' : 'Question rejected'
        );
    }

    /**
     * Integration-audit Step 8: bulk approve/reject. Unlike
     * QuestionController::bulkRetire() (all-or-nothing), a question that is
     * no longer in_review by the time its row locks is reported as
     * `skipped`, never mutated and never a request-aborting error — every
     * other valid id in the batch still proceeds. This is the "support
     * partial/stale conflicts safely" behaviour the single-item flow's 409
     * doesn't need to support at bulk scale.
     */
    public function bulkDecide(BulkReviewQuestionsRequest $request, QuestionAuditLogger $logger): JsonResponse
    {
        Gate::authorize('reviewAny', Question::class);

        $ids = $request->validated('question_ids');
        $approved = $request->string('decision')->value() === 'approve';
        $reason = $approved ? null : $request->string('reason')->trim()->value();
        $actor = $request->user();

        [$succeeded, $skipped] = DB::transaction(function () use ($ids, $approved, $reason, $actor, $logger) {
            $questions = Question::query()->whereIn('id', $ids)->lockForUpdate()->get()->keyBy('id');

            $succeeded = [];
            $skipped = [];

            foreach ($ids as $id) {
                $question = $questions->get($id);

                if (! $question) {
                    // Guarded against by `exists:questions,id`, but a row can
                    // still vanish (hard delete elsewhere) between validation
                    // and this lock — report it rather than throw.
                    $skipped[] = ['id' => $id, 'reason' => 'not_found'];

                    continue;
                }

                if ($question->status !== QuestionStatus::IN_REVIEW) {
                    $skipped[] = ['id' => $id, 'reason' => 'not_in_review', 'status' => $question->status->value];

                    continue;
                }

                $previousStatus = $question->status;
                $question->update([
                    'status' => $approved ? QuestionStatus::APPROVED : QuestionStatus::REJECTED,
                    'reviewed_by' => $actor->id,
                    'reviewed_at' => now(),
                    'rejection_reason' => $reason,
                ]);
                $logger->log(
                    $question,
                    $actor,
                    $approved ? QuestionReviewAction::APPROVED : QuestionReviewAction::REJECTED,
                    $previousStatus,
                    $question->status,
                    $reason,
                );

                $succeeded[] = $question;
            }

            return [$succeeded, $skipped];
        });

        foreach ($succeeded as $question) {
            if (! $question->creator) {
                continue;
            }

            app(InAppNotificationService::class)->send(
                $question->creator,
                'approval',
                $approved ? 'Question approved' : 'Question rejected',
                $approved
                    ? 'Your question is now eligible for approved assessment assembly.'
                    : 'Your question needs changes before it can be reviewed again.'.($reason ? " Reason: {$reason}" : ''),
                'question-bank',
                ['questionId' => $question->id],
            );
        }

        return $this->success([
            'succeeded' => collect($succeeded)->pluck('id')->values()->all(),
            'skipped' => $skipped,
            'counts' => [
                'succeeded' => count($succeeded),
                'skipped' => count($skipped),
            ],
        ], $approved ? 'Questions approved' : 'Questions rejected');
    }

    public function reopen(Request $request, Question $question, QuestionAuditLogger $logger): JsonResponse
    {
        Gate::authorize('reopen', $question);

        $previousStatus = $question->status;
        $question->update([
            'status' => QuestionStatus::IN_REVIEW,
            'reviewed_by' => null,
            'reviewed_at' => null,
            'rejection_reason' => null,
        ]);

        $logger->log($question, $request->user(), QuestionReviewAction::REOPENED, $previousStatus, QuestionStatus::IN_REVIEW);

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
            QuestionResource::make($question->fresh()->load(['topic', 'creator', 'reviewer', 'latestAiEdit.reviewer'])),
            'Question returned to review'
        );
    }
}
