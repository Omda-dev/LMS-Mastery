<?php

namespace App\Services\Question;

use App\Enums\QuestionReviewAction;
use App\Enums\QuestionStatus;
use App\Models\Question;
use App\Models\QuestionReview;
use App\Models\User;

/**
 * Phase QB-UX-1/2: durable status-transition history for Question Bank
 * governance actions.
 *
 * QB-UX-0 found that `question_reviews` already has exactly the right shape
 * (question_id, reviewer_id, action, from_status, to_status, comment,
 * reviewed_at) but nothing ever wrote to it — every existing transition
 * (approve/reject/archive) instead overwrites the Question row's own
 * reviewed_by/reviewed_at, losing prior history. This is the one place that
 * writes a QuestionReview row, so callers never duplicate that concern —
 * no parallel audit framework, just finally using the existing table.
 *
 * Originally scoped to single and bulk Retire only (Phase QB-UX-1/2).
 * Integration-audit Step 10 extends logging to approve/reject/reopen/bulk
 * approve/bulk reject (QuestionReviewController) — every question-status
 * transition this project makes now goes through this one method, so there
 * is still exactly one place that writes a QuestionReview row. Archive
 * (QuestionController::destroy()) remains untouched — out of this phase's
 * scope.
 */
class QuestionAuditLogger
{
    public function log(
        Question $question,
        User $actor,
        QuestionReviewAction $action,
        QuestionStatus $fromStatus,
        QuestionStatus $toStatus,
        ?string $comment = null,
    ): QuestionReview {
        return QuestionReview::create([
            'question_id' => $question->id,
            'reviewer_id' => $actor->id,
            'action' => $action,
            'from_status' => $fromStatus->value,
            'to_status' => $toStatus->value,
            'comment' => $comment,
            'reviewed_at' => now(),
        ]);
    }
}
