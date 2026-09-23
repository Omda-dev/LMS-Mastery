<?php

namespace Tests\Feature;

use App\Enums\QuestionStatus;
use App\Enums\RoleEnum;
use App\Models\Question;
use App\Models\QuestionReview;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Integration-audit Steps 8-10: Question Review bulk approve/reject,
 * pagination, and audit-log completeness.
 */
class QuestionReviewBulkPaginationAuditTest extends TestCase
{
    use RefreshDatabase;

    private function reviewer(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::CONTENT_REVIEWER->value);

        return $user;
    }

    private function topic(): Topic
    {
        return Topic::create(['name' => 'Bulk Review Topic '.uniqid()]);
    }

    private function question(Topic $topic, QuestionStatus $status = QuestionStatus::IN_REVIEW, string $source = 'ai', ?User $creator = null): Question
    {
        $creator = $creator ?? User::factory()->create();

        return Question::create([
            'created_by' => $creator->id,
            'topic_id' => $topic->id,
            'type' => 'numeric',
            'difficulty' => 'easy',
            'language' => 'en',
            'source' => $source,
            'ai_question_id' => $source === 'ai' ? 'qb-'.uniqid() : null,
            'content' => 'What is two plus two?',
            'correct_answer' => ['correct' => 4],
            'default_points' => 1,
            'status' => $status,
        ]);
    }

    // ==================== Step 8: bulk approve/reject ====================

    public function test_bulk_approve_transitions_every_in_review_question(): void
    {
        $topic = $this->topic();
        $a = $this->question($topic);
        $b = $this->question($topic);
        Sanctum::actingAs($this->reviewer(), ['*']);

        $response = $this->postJson('/api/question-reviews/bulk-decide', [
            'question_ids' => [$a->id, $b->id],
            'decision' => 'approve',
        ])->assertOk();

        $response->assertJsonPath('data.counts.succeeded', 2)
            ->assertJsonPath('data.counts.skipped', 0);
        $this->assertSame('approved', $a->fresh()->status->value);
        $this->assertSame('approved', $b->fresh()->status->value);
        $this->assertNotNull($a->fresh()->reviewed_at);
    }

    public function test_bulk_reject_requires_a_reason(): void
    {
        $topic = $this->topic();
        $a = $this->question($topic);
        Sanctum::actingAs($this->reviewer(), ['*']);

        $this->postJson('/api/question-reviews/bulk-decide', [
            'question_ids' => [$a->id],
            'decision' => 'reject',
        ])->assertStatus(422)->assertJsonValidationErrors('reason');

        $this->postJson('/api/question-reviews/bulk-decide', [
            'question_ids' => [$a->id],
            'decision' => 'reject',
            'reason' => 'Needs a clearer prompt.',
        ])->assertOk();

        $this->assertSame('rejected', $a->fresh()->status->value);
        $this->assertSame('Needs a clearer prompt.', $a->fresh()->rejection_reason);
    }

    /**
     * Unlike bulk-retire (all-or-nothing), a stale/invalid id in the batch is
     * reported as `skipped`, not an aborting error — the rest of the batch
     * still succeeds. This is the "support partial/stale conflicts safely"
     * requirement.
     */
    public function test_a_stale_or_already_decided_question_is_skipped_not_a_batch_failure(): void
    {
        $topic = $this->topic();
        $inReview = $this->question($topic);
        $alreadyApproved = $this->question($topic, QuestionStatus::APPROVED);
        Sanctum::actingAs($this->reviewer(), ['*']);

        $response = $this->postJson('/api/question-reviews/bulk-decide', [
            'question_ids' => [$inReview->id, $alreadyApproved->id],
            'decision' => 'approve',
        ])->assertOk();

        $response->assertJsonPath('data.counts.succeeded', 1)
            ->assertJsonPath('data.counts.skipped', 1)
            ->assertJsonPath('data.skipped.0.id', $alreadyApproved->id)
            ->assertJsonPath('data.skipped.0.reason', 'not_in_review');
        $this->assertSame('approved', $inReview->fresh()->status->value);
        // The already-approved question was never touched again (no
        // silent re-approval, no reviewed_at overwrite).
        $this->assertSame('approved', $alreadyApproved->fresh()->status->value);
    }

    public function test_duplicate_ids_in_the_batch_are_rejected(): void
    {
        $topic = $this->topic();
        $a = $this->question($topic);
        Sanctum::actingAs($this->reviewer(), ['*']);

        $this->postJson('/api/question-reviews/bulk-decide', [
            'question_ids' => [$a->id, $a->id],
            'decision' => 'approve',
        ])->assertStatus(422)->assertJsonValidationErrors('question_ids.1');
    }

    public function test_an_instructor_cannot_bulk_approve(): void
    {
        $topic = $this->topic();
        $a = $this->question($topic);
        $instructor = User::factory()->create();
        $instructor->assignRole(RoleEnum::INSTRUCTOR->value);
        Sanctum::actingAs($instructor, ['*']);

        $this->postJson('/api/question-reviews/bulk-decide', [
            'question_ids' => [$a->id],
            'decision' => 'approve',
        ])->assertForbidden();
        $this->assertSame('in_review', $a->fresh()->status->value);
    }

    public function test_single_item_review_still_works_after_bulk_support_was_added(): void
    {
        $topic = $this->topic();
        $a = $this->question($topic);
        Sanctum::actingAs($this->reviewer(), ['*']);

        $this->postJson("/api/questions/{$a->id}/review", ['decision' => 'approve'])->assertOk();
        $this->assertSame('approved', $a->fresh()->status->value);
    }

    // ==================== Step 9: pagination ====================

    public function test_review_queue_is_paginated(): void
    {
        $topic = $this->topic();
        for ($i = 0; $i < 25; $i++) {
            $this->question($topic);
        }
        Sanctum::actingAs($this->reviewer(), ['*']);

        $first = $this->getJson('/api/question-reviews?status=in_review&per_page=10')->assertOk();
        $first->assertJsonPath('data.meta.per_page', 10)
            ->assertJsonPath('data.meta.current_page', 1)
            ->assertJsonPath('data.meta.total', 25)
            ->assertJsonPath('data.meta.last_page', 3);
        $this->assertCount(10, $first->json('data.items'));

        $second = $this->getJson('/api/question-reviews?status=in_review&per_page=10&page=2')->assertOk();
        $second->assertJsonPath('data.meta.current_page', 2);
        $this->assertCount(10, $second->json('data.items'));

        // No overlap between pages.
        $firstIds = collect($first->json('data.items'))->pluck('id');
        $secondIds = collect($second->json('data.items'))->pluck('id');
        $this->assertEmpty($firstIds->intersect($secondIds));
    }

    public function test_pagination_preserves_the_status_filter(): void
    {
        $topic = $this->topic();
        $this->question($topic, QuestionStatus::IN_REVIEW);
        $this->question($topic, QuestionStatus::APPROVED);
        $this->question($topic, QuestionStatus::APPROVED);
        Sanctum::actingAs($this->reviewer(), ['*']);

        $response = $this->getJson('/api/question-reviews?status=approved&per_page=1')->assertOk();
        $this->assertCount(1, $response->json('data.items'));
        $this->assertSame('approved', $response->json('data.items.0.status'));
    }

    // Product requirement: Question Review keeps Draft but must never
    // surface Archived questions.
    public function test_draft_questions_appear_in_the_review_queue(): void
    {
        $topic = $this->topic();
        $draft = $this->question($topic, QuestionStatus::DRAFT);
        Sanctum::actingAs($this->reviewer(), ['*']);

        $response = $this->getJson('/api/question-reviews?status=draft')->assertOk();
        $this->assertCount(1, $response->json('data.items'));
        $this->assertSame($draft->id, $response->json('data.items.0.id'));
        $this->assertSame('draft', $response->json('data.items.0.status'));
    }

    public function test_archived_status_is_rejected_by_the_review_queue(): void
    {
        $topic = $this->topic();
        $archived = $this->question($topic, QuestionStatus::ARCHIVED);
        Sanctum::actingAs($this->reviewer(), ['*']);

        $this->getJson('/api/question-reviews?status=archived')->assertStatus(422);

        // Archived is rejected only as a Question Review filter — the
        // status itself, and the question, are untouched in the domain.
        $this->assertDatabaseHas('question_bank', [
            'id' => $archived->id,
            'status' => QuestionStatus::ARCHIVED->value,
        ]);
    }

    public function test_other_review_states_remain_unaffected_by_the_archived_exclusion(): void
    {
        $topic = $this->topic();
        $this->question($topic, QuestionStatus::IN_REVIEW);
        $this->question($topic, QuestionStatus::APPROVED);
        $this->question($topic, QuestionStatus::REJECTED);
        $this->question($topic, QuestionStatus::RETIRED);
        Sanctum::actingAs($this->reviewer(), ['*']);

        foreach (['in_review', 'approved', 'rejected', 'retired'] as $status) {
            $response = $this->getJson("/api/question-reviews?status={$status}")->assertOk();
            $this->assertCount(1, $response->json('data.items'));
            $this->assertSame($status, $response->json('data.items.0.status'));
        }
    }

    public function test_counts_remain_correct_regardless_of_page_size(): void
    {
        $topic = $this->topic();
        $this->question($topic, QuestionStatus::IN_REVIEW);
        $this->question($topic, QuestionStatus::IN_REVIEW);
        $this->question($topic, QuestionStatus::APPROVED);
        Sanctum::actingAs($this->reviewer(), ['*']);

        $response = $this->getJson('/api/question-reviews?status=in_review&per_page=1')->assertOk();
        $this->assertCount(1, $response->json('data.items')); // page is small
        $response->assertJsonPath('data.counts.inReview', 2) // but counts are global
            ->assertJsonPath('data.counts.approved', 1);
    }

    public function test_default_page_and_per_page_match_the_question_bank_listing_convention(): void
    {
        $topic = $this->topic();
        $this->question($topic);
        Sanctum::actingAs($this->reviewer(), ['*']);

        $this->getJson('/api/question-reviews')->assertOk()
            ->assertJsonPath('data.meta.current_page', 1)
            ->assertJsonPath('data.meta.per_page', 20);
    }

    // ==================== Step 10: audit log completeness ====================

    public function test_approve_creates_an_audit_row(): void
    {
        $topic = $this->topic();
        $question = $this->question($topic);
        $reviewer = $this->reviewer();
        Sanctum::actingAs($reviewer, ['*']);

        $this->postJson("/api/questions/{$question->id}/review", ['decision' => 'approve'])->assertOk();

        $this->assertDatabaseHas('question_reviews', [
            'question_id' => $question->id,
            'reviewer_id' => $reviewer->id,
            'action' => 'approved',
            'from_status' => 'in_review',
            'to_status' => 'approved',
        ]);
        $this->assertSame(1, QuestionReview::query()->where('question_id', $question->id)->count());
    }

    public function test_reject_creates_an_audit_row_with_the_reason_as_comment(): void
    {
        $topic = $this->topic();
        $question = $this->question($topic);
        $reviewer = $this->reviewer();
        Sanctum::actingAs($reviewer, ['*']);

        $this->postJson("/api/questions/{$question->id}/review", [
            'decision' => 'reject',
            'reason' => 'Ambiguous wording.',
        ])->assertOk();

        $this->assertDatabaseHas('question_reviews', [
            'question_id' => $question->id,
            'reviewer_id' => $reviewer->id,
            'action' => 'rejected',
            'from_status' => 'in_review',
            'to_status' => 'rejected',
            'comment' => 'Ambiguous wording.',
        ]);
    }

    public function test_reopen_creates_an_audit_row(): void
    {
        $topic = $this->topic();
        $question = $this->question($topic, QuestionStatus::REJECTED);
        $reviewer = $this->reviewer();
        Sanctum::actingAs($reviewer, ['*']);

        $this->postJson("/api/questions/{$question->id}/reopen")->assertOk();

        $this->assertDatabaseHas('question_reviews', [
            'question_id' => $question->id,
            'reviewer_id' => $reviewer->id,
            'action' => 'reopened',
            'from_status' => 'rejected',
            'to_status' => 'in_review',
        ]);
    }

    public function test_bulk_approve_creates_one_audit_row_per_succeeded_question_and_none_for_skipped(): void
    {
        $topic = $this->topic();
        $inReview = $this->question($topic);
        $alreadyApproved = $this->question($topic, QuestionStatus::APPROVED);
        $reviewer = $this->reviewer();
        Sanctum::actingAs($reviewer, ['*']);

        $this->postJson('/api/question-reviews/bulk-decide', [
            'question_ids' => [$inReview->id, $alreadyApproved->id],
            'decision' => 'approve',
        ])->assertOk();

        $this->assertSame(1, QuestionReview::query()->where('question_id', $inReview->id)->count());
        $this->assertSame(0, QuestionReview::query()->where('question_id', $alreadyApproved->id)->count());
    }

    public function test_bulk_reject_creates_audit_rows_with_the_shared_reason_as_comment(): void
    {
        $topic = $this->topic();
        $a = $this->question($topic);
        $b = $this->question($topic);
        $reviewer = $this->reviewer();
        Sanctum::actingAs($reviewer, ['*']);

        $this->postJson('/api/question-reviews/bulk-decide', [
            'question_ids' => [$a->id, $b->id],
            'decision' => 'reject',
            'reason' => 'Duplicate content.',
        ])->assertOk();

        $this->assertDatabaseHas('question_reviews', ['question_id' => $a->id, 'action' => 'rejected', 'comment' => 'Duplicate content.']);
        $this->assertDatabaseHas('question_reviews', ['question_id' => $b->id, 'action' => 'rejected', 'comment' => 'Duplicate content.']);
    }

    public function test_retire_audit_logging_is_unaffected_by_the_new_review_logging(): void
    {
        $topic = $this->topic();
        $question = $this->question($topic, QuestionStatus::APPROVED, 'human');
        $admin = User::factory()->create();
        $admin->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);
        Sanctum::actingAs($admin, ['*']);

        $this->postJson("/api/questions/{$question->id}/retire")->assertOk();

        $this->assertDatabaseHas('question_reviews', ['question_id' => $question->id, 'action' => 'retired']);
        // Exactly one row — retire logging isn't duplicated by anything the
        // review-logging changes added.
        $this->assertSame(1, QuestionReview::query()->where('question_id', $question->id)->count());
    }

    public function test_instructor_review_queue_is_scoped_to_their_own_questions(): void
    {
        $topic = $this->topic();
        $instructor1 = User::factory()->create();
        $instructor1->assignRole(RoleEnum::INSTRUCTOR->value);
        $instructor2 = User::factory()->create();
        $instructor2->assignRole(RoleEnum::INSTRUCTOR->value);

        $q1 = $this->question($topic, QuestionStatus::DRAFT, 'human', $instructor1);
        $q2 = $this->question($topic, QuestionStatus::DRAFT, 'human', $instructor2);

        Sanctum::actingAs($instructor1, ['*']);
        $response = $this->getJson('/api/question-reviews?status=draft')->assertOk();
        $response->assertJsonPath('data.meta.total', 1)
            ->assertJsonPath('data.counts.draft', 1)
            ->assertJsonPath('data.items.0.id', $q1->id);

        $reviewer = $this->reviewer();
        Sanctum::actingAs($reviewer, ['*']);
        $reviewerResponse = $this->getJson('/api/question-reviews?status=draft')->assertOk();
        $reviewerResponse->assertJsonPath('data.meta.total', 2)
            ->assertJsonPath('data.counts.draft', 2);
    }

    public function test_instructor_can_submit_own_draft_question_for_review(): void
    {
        $topic = $this->topic();
        $instructor = User::factory()->create();
        $instructor->assignRole(RoleEnum::INSTRUCTOR->value);
        $question = $this->question($topic, QuestionStatus::DRAFT, 'human', $instructor);

        Sanctum::actingAs($instructor, ['*']);
        $this->postJson("/api/questions/{$question->id}/submit-review")->assertOk();
        $this->assertSame(QuestionStatus::IN_REVIEW, $question->fresh()->status);
    }

    public function test_instructor_cannot_submit_other_instructors_draft_question(): void
    {
        $topic = $this->topic();
        $instructor1 = User::factory()->create();
        $instructor1->assignRole(RoleEnum::INSTRUCTOR->value);
        $instructor2 = User::factory()->create();
        $instructor2->assignRole(RoleEnum::INSTRUCTOR->value);
        $question = $this->question($topic, QuestionStatus::DRAFT, 'human', $instructor1);

        Sanctum::actingAs($instructor2, ['*']);
        $this->postJson("/api/questions/{$question->id}/submit-review")->assertForbidden();
        $this->assertSame(QuestionStatus::DRAFT, $question->fresh()->status);
    }
}
