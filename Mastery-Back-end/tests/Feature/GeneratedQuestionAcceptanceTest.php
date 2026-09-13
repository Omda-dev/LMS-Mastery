<?php

namespace Tests\Feature;

use App\Enums\QuestionStatus;
use App\Enums\RoleEnum;
use App\Models\AcademicNode;
use App\Models\AcademicScopeAssignment;
use App\Models\Question;
use App\Models\QuestionReview;
use App\Models\Topic;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Product intent: TWO separate approvals.
 *
 *   1. GENERATION ACCEPTANCE (this file) — the Instructor/Academic who
 *      generated an AI question accepts it from GenerateWithAiModal's
 *      results screen: DRAFT -> IN_REVIEW, via
 *      QuestionController::acceptGenerated() / QuestionPolicy::acceptGenerated().
 *      Audited as QuestionReviewAction::GENERATION_ACCEPTED.
 *
 *   2. GOVERNANCE APPROVAL (QuestionReviewController::decide(), unchanged,
 *      exercised only far enough here to prove #1 never bypasses or
 *      substitutes for it) — Content Reviewer/Academic Administrator:
 *      IN_REVIEW -> APPROVED/REJECTED.
 *
 * These must never be confused: acceptGenerated() must never set APPROVED,
 * never call decide(), and never change `source`.
 */
class GeneratedQuestionAcceptanceTest extends TestCase
{
    use RefreshDatabase;

    // ==================== helpers ====================

    private function instructor(string $suffix = ''): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::INSTRUCTOR->value);

        return $user;
    }

    private function academic(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);

        return $user;
    }

    private function reviewer(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::CONTENT_REVIEWER->value);

        return $user;
    }

    private function student(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);

        return $user;
    }

    private function topic(): Topic
    {
        return Topic::create(['name' => 'Generation Acceptance Topic '.uniqid()]);
    }

    /** A canonical AI-sourced question, as DirectQuestionGenerationController now creates it. */
    private function aiDraft(User $creator, Topic $topic, array $overrides = []): Question
    {
        return Question::create(array_merge([
            'created_by' => $creator->id,
            'topic_id' => $topic->id,
            'ai_question_id' => 'qb-'.uniqid(),
            'type' => 'numeric',
            'difficulty' => 'easy',
            'language' => 'en',
            'source' => 'ai',
            'generation_brief' => 'AI Question Bank · module 1 · session all',
            'content' => 'What is two plus two?',
            'correct_answer' => ['correct' => 4],
            'default_points' => 1,
            'status' => QuestionStatus::DRAFT,
        ], $overrides));
    }

    private function accept(Question $question)
    {
        return $this->postJson("/api/questions/{$question->id}/accept-generated");
    }

    private function editPayload(array $overrides = []): array
    {
        return array_merge([
            'text' => 'What is three plus three?',
            'type' => 'numeric',
            'topic_id' => null, // filled by caller
            'difficulty' => 'medium',
            'marks' => 2,
            'language' => 'en',
            'explanation' => null,
            'answer' => ['correct' => 6],
        ], $overrides);
    }

    // ==================== 4/5/G: who can edit a draft AI question ====================

    public function test_creator_instructor_can_edit_their_own_ai_draft(): void
    {
        $instructor = $this->instructor();
        $topic = $this->topic();
        $question = $this->aiDraft($instructor, $topic);
        Sanctum::actingAs($instructor, ['*']);

        $this->putJson("/api/questions/{$question->id}", $this->editPayload(['topic_id' => $topic->id]))
            ->assertOk()
            ->assertJsonPath('data.text', 'What is three plus three?')
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.source', 'ai');
    }

    public function test_another_instructor_cannot_edit_someone_elses_ai_draft(): void
    {
        $owner = $this->instructor();
        $other = $this->instructor();
        $topic = $this->topic();
        $question = $this->aiDraft($owner, $topic);
        Sanctum::actingAs($other, ['*']);

        $this->putJson("/api/questions/{$question->id}", $this->editPayload(['topic_id' => $topic->id]))
            ->assertForbidden();

        $this->assertSame('What is two plus two?', $question->fresh()->content);
    }

    // ==================== 6/7/8: acceptGenerated() transition + audit ====================

    public function test_accept_generated_transitions_only_draft_to_in_review(): void
    {
        $instructor = $this->instructor();
        $topic = $this->topic();
        $question = $this->aiDraft($instructor, $topic);
        Sanctum::actingAs($instructor, ['*']);

        $this->accept($question)
            ->assertOk()
            ->assertJsonPath('data.status', 'in_review')
            ->assertJsonPath('data.source', 'ai');

        $fresh = $question->fresh();
        $this->assertSame('in_review', $fresh->status->value);
        // Never governance-approved, never touched by decide()'s fields.
        $this->assertNotSame('approved', $fresh->status->value);
        $this->assertNull($fresh->reviewed_by);
        $this->assertNull($fresh->reviewed_at);
    }

    public function test_accept_generated_writes_a_generation_accepted_audit_row_distinct_from_governance_approval(): void
    {
        $instructor = $this->instructor();
        $topic = $this->topic();
        $question = $this->aiDraft($instructor, $topic);
        Sanctum::actingAs($instructor, ['*']);

        $this->accept($question)->assertOk();

        $this->assertDatabaseHas('question_reviews', [
            'question_id' => $question->id,
            'reviewer_id' => $instructor->id,
            'action' => 'generation_accepted',
            'from_status' => 'draft',
            'to_status' => 'in_review',
        ]);
        // Never the governance action name.
        $this->assertDatabaseMissing('question_reviews', [
            'question_id' => $question->id,
            'action' => 'approved',
        ]);
        $this->assertSame(1, QuestionReview::query()->where('question_id', $question->id)->count());
    }

    // ==================== 9/I/J: idempotency, double-click / retry ====================

    public function test_double_accept_generated_returns_409_and_does_not_duplicate_the_audit_row(): void
    {
        $instructor = $this->instructor();
        $topic = $this->topic();
        $question = $this->aiDraft($instructor, $topic);
        Sanctum::actingAs($instructor, ['*']);

        $this->accept($question)->assertOk();
        // A second click, or a client retry after a dropped response.
        $this->accept($question)->assertStatus(409);

        $this->assertSame('in_review', $question->fresh()->status->value);
        $this->assertSame(1, QuestionReview::query()
            ->where('question_id', $question->id)
            ->where('action', 'generation_accepted')
            ->count());
    }

    // ==================== D: approve without editing ====================

    public function test_approve_without_editing_writes_only_the_acceptance_audit(): void
    {
        $instructor = $this->instructor();
        $topic = $this->topic();
        $question = $this->aiDraft($instructor, $topic);
        Sanctum::actingAs($instructor, ['*']);

        $this->accept($question)->assertOk();

        $this->assertSame(0, QuestionReview::query()->where('question_id', $question->id)->where('action', 'ai_generated_question_edited')->count());
        $this->assertSame(1, QuestionReview::query()->where('question_id', $question->id)->where('action', 'generation_accepted')->count());
    }

    // ==================== B/F: edit then approve ====================

    public function test_edit_then_approve_writes_both_audits_ends_in_review_and_keeps_ai_source(): void
    {
        $instructor = $this->instructor();
        $topic = $this->topic();
        $question = $this->aiDraft($instructor, $topic);
        Sanctum::actingAs($instructor, ['*']);

        $this->putJson("/api/questions/{$question->id}", $this->editPayload(['topic_id' => $topic->id]))->assertOk();
        $this->accept($question)->assertOk();

        $this->assertDatabaseHas('question_reviews', ['question_id' => $question->id, 'action' => 'ai_generated_question_edited', 'from_status' => 'draft', 'to_status' => 'draft']);
        $this->assertDatabaseHas('question_reviews', ['question_id' => $question->id, 'action' => 'generation_accepted', 'from_status' => 'draft', 'to_status' => 'in_review']);

        $fresh = $question->fresh();
        $this->assertSame('in_review', $fresh->status->value);
        $this->assertSame('ai', $fresh->source->value);
        $this->assertSame('What is three plus three?', $fresh->content);
    }

    // ==================== C: edit then close without approving ====================

    public function test_edit_without_accepting_persists_the_edit_but_leaves_the_question_draft_and_out_of_the_review_queue(): void
    {
        $instructor = $this->instructor();
        $topic = $this->topic();
        $question = $this->aiDraft($instructor, $topic);
        Sanctum::actingAs($instructor, ['*']);

        $this->putJson("/api/questions/{$question->id}", $this->editPayload(['topic_id' => $topic->id]))->assertOk();

        $fresh = $question->fresh();
        $this->assertSame('draft', $fresh->status->value);
        $this->assertSame('What is three plus three?', $fresh->content);
        $this->assertDatabaseHas('question_reviews', ['question_id' => $question->id, 'action' => 'ai_generated_question_edited']);

        $queue = $this->getJson('/api/question-reviews?status=in_review')->assertOk();
        $ids = collect($queue->json('data.items'))->pluck('id');
        $this->assertNotContains($question->id, $ids);
    }

    // ==================== 10/11: AI edit audit — AI only, meaningful changes only ====================

    public function test_ai_edit_writes_the_audit_regardless_of_which_legitimate_update_call_reached_it(): void
    {
        // Academic editing an AI question already in_review (not the modal
        // path, but the same canonical update() endpoint) must log the same
        // AI_GENERATED_QUESTION_EDITED event — one consistent mechanism.
        $academic = $this->academic();
        $topic = $this->topic();
        $question = $this->aiDraft($academic, $topic, ['status' => QuestionStatus::IN_REVIEW]);
        Sanctum::actingAs($academic, ['*']);

        $this->putJson("/api/questions/{$question->id}", $this->editPayload(['topic_id' => $topic->id]))->assertOk();

        $this->assertDatabaseHas('question_reviews', [
            'question_id' => $question->id,
            'reviewer_id' => $academic->id,
            'action' => 'ai_generated_question_edited',
            'from_status' => 'in_review',
            'to_status' => 'in_review',
        ]);
    }

    public function test_human_question_editing_never_receives_the_ai_edit_audit(): void
    {
        $instructor = $this->instructor();
        $topic = $this->topic();
        $question = Question::create([
            'created_by' => $instructor->id,
            'topic_id' => $topic->id,
            'type' => 'numeric',
            'difficulty' => 'easy',
            'language' => 'en',
            'source' => 'human',
            'content' => 'What is two plus two?',
            'correct_answer' => ['correct' => 4],
            'default_points' => 1,
            'status' => QuestionStatus::DRAFT,
        ]);
        Sanctum::actingAs($instructor, ['*']);

        $this->putJson("/api/questions/{$question->id}", $this->editPayload(['topic_id' => $topic->id]))->assertOk();

        $this->assertSame(0, QuestionReview::query()->where('question_id', $question->id)->count());
    }

    public function test_a_no_op_save_that_changes_nothing_does_not_log_an_ai_edit_audit(): void
    {
        $instructor = $this->instructor();
        $topic = $this->topic();
        $question = $this->aiDraft($instructor, $topic);
        Sanctum::actingAs($instructor, ['*']);

        // Identical values to what aiDraft() already stored.
        $this->putJson("/api/questions/{$question->id}", [
            'text' => 'What is two plus two?',
            'type' => 'numeric',
            'topic_id' => $topic->id,
            'difficulty' => 'easy',
            'marks' => 1,
            'language' => 'en',
            'explanation' => null,
            'answer' => ['correct' => 4],
        ])->assertOk();

        $this->assertSame(0, QuestionReview::query()->where('question_id', $question->id)->count());
    }

    // ==================== 12/L: source immutability, end to end ====================

    public function test_full_lifecycle_source_stays_ai_through_edit_and_acceptance_and_reviewer_sees_editor_metadata(): void
    {
        $instructor = $this->instructor();
        $topic = $this->topic();
        $question = $this->aiDraft($instructor, $topic);
        Sanctum::actingAs($instructor, ['*']);

        $edit = $this->editPayload(['topic_id' => $topic->id]);
        $edit['source'] = 'human'; // attempted mutation
        $this->putJson("/api/questions/{$question->id}", $edit)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('source');
        $this->assertSame('ai', $question->fresh()->source->value);

        // A legitimate edit (no `source` key) still succeeds and source stays AI.
        $this->putJson("/api/questions/{$question->id}", $this->editPayload(['topic_id' => $topic->id]))->assertOk();
        $this->assertSame('ai', $question->fresh()->source->value);

        $this->accept($question)->assertOk();
        $this->assertSame('ai', $question->fresh()->source->value);
        $this->assertSame('in_review', $question->fresh()->status->value);

        // 15: reviewer sees Source: AI + editor metadata via the review queue.
        $reviewer = $this->reviewer();
        Sanctum::actingAs($reviewer, ['*']);
        $item = collect(
            $this->getJson('/api/question-reviews?status=in_review')->assertOk()->json('data.items')
        )->firstWhere('id', $question->id);

        $this->assertSame('ai', $item['source']);
        $this->assertSame($instructor->id, $item['latest_ai_edit']['user_id']);
        $this->assertSame($instructor->name, $item['latest_ai_edit']['name']);
        $this->assertSame(RoleEnum::INSTRUCTOR->value, $item['latest_ai_edit']['role']);
        $this->assertNotNull($item['latest_ai_edit']['edited_at']);

        // 16/M: governance approve/reject afterward is completely unaffected.
        $this->postJson("/api/questions/{$question->id}/review", ['decision' => 'approve'])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');
        $this->assertDatabaseHas('question_reviews', [
            'question_id' => $question->id,
            'reviewer_id' => $reviewer->id,
            'action' => 'approved',
            'from_status' => 'in_review',
            'to_status' => 'approved',
        ]);
    }

    // ==================== 13/14: review queue visibility ====================

    public function test_review_queue_excludes_drafts_and_includes_only_accepted_generated_questions(): void
    {
        $instructor = $this->instructor();
        $topic = $this->topic();
        $accepted = $this->aiDraft($instructor, $topic);
        $untouched = $this->aiDraft($instructor, $topic);
        Sanctum::actingAs($instructor, ['*']);
        $this->accept($accepted)->assertOk();

        $reviewer = $this->reviewer();
        Sanctum::actingAs($reviewer, ['*']);
        $ids = collect($this->getJson('/api/question-reviews?status=in_review')->assertOk()->json('data.items'))->pluck('id');

        $this->assertContains($accepted->id, $ids);
        $this->assertNotContains($untouched->id, $ids);
    }

    // ==================== E: Academic generates -> same modal workflow ====================

    public function test_academic_can_accept_and_edit_their_own_generated_draft_the_same_way_as_an_instructor(): void
    {
        $academic = $this->academic();
        $topic = $this->topic();
        $question = $this->aiDraft($academic, $topic);
        Sanctum::actingAs($academic, ['*']);

        $this->putJson("/api/questions/{$question->id}", $this->editPayload(['topic_id' => $topic->id]))->assertOk();
        $this->accept($question)->assertOk()->assertJsonPath('data.status', 'in_review');

        $this->assertDatabaseHas('question_reviews', ['question_id' => $question->id, 'action' => 'generation_accepted', 'reviewer_id' => $academic->id]);
    }

    // ==================== G/H: authorization boundaries on acceptGenerated() ====================

    public function test_another_instructor_cannot_accept_someone_elses_generated_draft(): void
    {
        $owner = $this->instructor();
        $other = $this->instructor();
        $topic = $this->topic();
        $question = $this->aiDraft($owner, $topic);
        Sanctum::actingAs($other, ['*']);

        $this->accept($question)->assertForbidden();
        $this->assertSame('draft', $question->fresh()->status->value);
    }

    public function test_content_reviewer_cannot_accept_generated_even_though_they_govern_review(): void
    {
        $instructor = $this->instructor();
        $topic = $this->topic();
        $question = $this->aiDraft($instructor, $topic);
        $reviewer = $this->reviewer();
        Sanctum::actingAs($reviewer, ['*']);

        $this->accept($question)->assertForbidden();
        $this->assertSame('draft', $question->fresh()->status->value);
    }

    public function test_system_administrator_cannot_accept_generated(): void
    {
        $instructor = $this->instructor();
        $topic = $this->topic();
        $question = $this->aiDraft($instructor, $topic);
        $systemAdmin = User::factory()->create();
        $systemAdmin->assignRole(RoleEnum::SYSTEM_ADMINISTRATOR->value);
        Sanctum::actingAs($systemAdmin, ['*']);

        $this->accept($question)->assertForbidden();
    }

    public function test_accept_generated_rejects_a_human_sourced_question_even_for_its_own_creator(): void
    {
        $instructor = $this->instructor();
        $topic = $this->topic();
        $question = Question::create([
            'created_by' => $instructor->id,
            'topic_id' => $topic->id,
            'type' => 'numeric',
            'difficulty' => 'easy',
            'language' => 'en',
            'source' => 'human',
            'content' => 'What is two plus two?',
            'correct_answer' => ['correct' => 4],
            'default_points' => 1,
            'status' => QuestionStatus::DRAFT,
        ]);
        Sanctum::actingAs($instructor, ['*']);

        $this->accept($question)->assertForbidden();
    }

    public function test_accept_generated_rejects_a_question_already_past_draft(): void
    {
        $instructor = $this->instructor();
        $topic = $this->topic();
        $question = $this->aiDraft($instructor, $topic, ['status' => QuestionStatus::IN_REVIEW]);
        Sanctum::actingAs($instructor, ['*']);

        $this->accept($question)->assertStatus(409);
    }

    // ==================== K: edit validation failure ====================

    public function test_edit_validation_failure_leaves_the_question_unchanged_and_draft(): void
    {
        $instructor = $this->instructor();
        $topic = $this->topic();
        $question = $this->aiDraft($instructor, $topic);
        Sanctum::actingAs($instructor, ['*']);

        $this->putJson("/api/questions/{$question->id}", $this->editPayload([
            'topic_id' => $topic->id,
            'marks' => -5, // invalid: marks must be > 0
        ]))->assertUnprocessable();

        $fresh = $question->fresh();
        $this->assertSame('draft', $fresh->status->value);
        $this->assertSame('What is two plus two?', $fresh->content);
        $this->assertSame(0, QuestionReview::query()->where('question_id', $question->id)->count());
    }

    // ==================== A: generate a batch, approve only some ====================

    public function test_generating_a_batch_and_accepting_only_some_leaves_the_rest_as_untouched_drafts(): void
    {
        config(['question_bank.enabled' => true, 'question_bank.base_url' => 'http://qb.test:8002']);
        $diploma = AcademicNode::query()->create(['level' => 'diploma', 'title' => 'AI', 'status' => 'active']);
        $topic = Topic::query()->create([
            'name' => 'Batch Topic', 'diploma_node_id' => $diploma->id,
            'kind' => 'topic', 'status' => 'active', 'display_order' => 1,
        ]);
        DB::table('modules')->insert(['diploma_id' => 'ai', 'module_id' => 1, 'module_name' => 'Batch Topic', 'updated_at' => now()]);
        DB::table('sessions_chatbot')->insert(['diploma_id' => 'ai', 'module_id' => 1, 'session_id' => '1_0', 'session_name' => 'A', 'updated_at' => now()]);

        $instructor = $this->instructor();
        AcademicScopeAssignment::query()->create(['user_id' => $instructor->id, 'diploma_node_id' => $diploma->id, 'group_id' => null]);
        Sanctum::actingAs($instructor, ['*']);

        $qbQuestion = fn (string $id) => [
            'id' => $id, 'module_id' => '1', 'session_id' => '1_0',
            'type' => 'mcq', 'difficulty' => 'easy', 'mark' => 1,
            'question_text' => "Q {$id}?", 'answer' => 'Alpha', 'options' => ['Alpha', 'Beta', 'Gamma'],
        ];
        Http::fake(['*/api/question-bank/generate' => Http::response([
            'status' => 'success',
            'questions' => array_map($qbQuestion, ['b-1', 'b-2', 'b-3']),
        ], 201)]);

        $this->postJson('/api/questions/generate', [
            'academic_context' => ['topics' => [[
                'topic_id' => $topic->id, 'session_ids' => ['1_0'],
                'difficulty' => ['easy' => 3, 'medium' => 0, 'hard' => 0],
            ]]],
            'total_questions' => 3,
            'types' => ['single_choice' => 3, 'multiple_response' => 0, 'true_false' => 0, 'short_answer' => 0, 'numeric' => 0, 'open_response' => 0, 'code' => 0],
        ])->assertStatus(201)->assertJsonPath('data.total_imported', 3);

        $all = Question::query()->whereIn('ai_question_id', ['b-1', 'b-2', 'b-3'])->get()->keyBy('ai_question_id');
        $this->assertCount(3, $all);
        $this->assertTrue($all->every(fn (Question $q) => $q->status === QuestionStatus::DRAFT));

        // Accept 2 of the 3.
        $this->accept($all['b-1'])->assertOk();
        $this->accept($all['b-2'])->assertOk();

        $this->assertSame('in_review', $all['b-1']->fresh()->status->value);
        $this->assertSame('in_review', $all['b-2']->fresh()->status->value);
        $this->assertSame('draft', $all['b-3']->fresh()->status->value); // never deleted, never approved
        $this->assertSame('ai', $all['b-3']->fresh()->source->value);

        $reviewer = $this->reviewer();
        Sanctum::actingAs($reviewer, ['*']);
        $queueIds = collect($this->getJson('/api/question-reviews?status=in_review')->assertOk()->json('data.items'))->pluck('id');
        $this->assertContains($all['b-1']->id, $queueIds);
        $this->assertContains($all['b-2']->id, $queueIds);
        $this->assertNotContains($all['b-3']->id, $queueIds);
    }

    // ==================== Practice-visibility regression (audit fix 1) ====================

    /**
     * End-to-end regression for the audit finding: a direct-generated AI
     * question must never leak into student Practice, neither while
     * awaiting generation acceptance (draft) nor immediately after it
     * (in_review) — only real governance approval (or the reserved PRACTICE
     * status) makes a question practice-visible. Deliberately exercises the
     * real generate() -> accept-generated() endpoints and the real student
     * practice endpoint, not just Question::eligibleForPractice() in
     * isolation (that scope-level coverage lives in QuestionGovernanceApiTest).
     */
    public function test_a_direct_generated_ai_question_never_appears_in_student_practice_before_or_after_acceptance(): void
    {
        config(['question_bank.enabled' => true, 'question_bank.base_url' => 'http://qb.test:8002']);
        $diploma = AcademicNode::query()->create(['level' => 'diploma', 'title' => 'AI', 'status' => 'active']);
        $topic = Topic::query()->create([
            'name' => 'Practice Regression Topic', 'diploma_node_id' => $diploma->id,
            'kind' => 'topic', 'status' => 'active', 'display_order' => 1,
        ]);
        DB::table('modules')->insert(['diploma_id' => 'ai', 'module_id' => 1, 'module_name' => 'Practice Regression Topic', 'updated_at' => now()]);
        DB::table('sessions_chatbot')->insert(['diploma_id' => 'ai', 'module_id' => 1, 'session_id' => '1_0', 'session_name' => 'A', 'updated_at' => now()]);

        $instructor = $this->instructor();
        AcademicScopeAssignment::query()->create(['user_id' => $instructor->id, 'diploma_node_id' => $diploma->id, 'group_id' => null]);
        Sanctum::actingAs($instructor, ['*']);

        Http::fake(['*/api/question-bank/generate' => Http::response([
            'status' => 'success',
            'questions' => [[
                'id' => 'practice-leak-1', 'module_id' => '1', 'session_id' => '1_0',
                'type' => 'mcq', 'difficulty' => 'easy', 'mark' => 1,
                'question_text' => 'Practice leak Q?', 'answer' => 'Alpha', 'options' => ['Alpha', 'Beta', 'Gamma'],
            ]],
        ], 201)]);

        // 1/2. Generate through the real Direct Question Generation path and
        // confirm it is persisted as DRAFT.
        $this->postJson('/api/questions/generate', [
            'academic_context' => ['topics' => [[
                'topic_id' => $topic->id, 'session_ids' => ['1_0'],
                'difficulty' => ['easy' => 1, 'medium' => 0, 'hard' => 0],
            ]]],
            'total_questions' => 1,
            'types' => ['single_choice' => 1, 'multiple_response' => 0, 'true_false' => 0, 'short_answer' => 0, 'numeric' => 0, 'open_response' => 0, 'code' => 0],
        ])->assertStatus(201);

        $question = Question::query()->where('ai_question_id', 'practice-leak-1')->firstOrFail();
        $this->assertSame('draft', $question->status->value);
        $this->assertSame('ai', $question->source->value);

        // 3/4. The student practice endpoint must not return it while draft.
        $student = $this->student();
        Sanctum::actingAs($student, ['*']);
        $draftPracticeIds = collect($this->getJson('/api/student/practice/questions')->assertOk()->json('data'))->pluck('id');
        $this->assertNotContains($question->id, $draftPracticeIds);

        // 5. Accept it -> in_review.
        Sanctum::actingAs($instructor, ['*']);
        $this->accept($question)->assertOk();
        $this->assertSame('in_review', $question->fresh()->status->value);

        // 6. Still not practice-visible merely because it was accepted.
        Sanctum::actingAs($student, ['*']);
        $inReviewPracticeIds = collect($this->getJson('/api/student/practice/questions')->assertOk()->json('data'))->pluck('id');
        $this->assertNotContains($question->id, $inReviewPracticeIds);
    }

    // ==================== Notification-timing regression (audit fix 2) ====================

    public function test_editing_a_draft_ai_generated_question_sends_zero_review_notifications(): void
    {
        $instructor = $this->instructor();
        $topic = $this->topic();
        $question = $this->aiDraft($instructor, $topic);
        Sanctum::actingAs($instructor, ['*']);

        $this->putJson("/api/questions/{$question->id}", $this->editPayload(['topic_id' => $topic->id]))->assertOk();

        $this->assertSame(0, UserNotification::query()->where('title', 'Question needs review')->count());
    }

    public function test_editing_a_draft_human_question_sends_zero_review_notifications(): void
    {
        $instructor = $this->instructor();
        $topic = $this->topic();
        $question = Question::create([
            'created_by' => $instructor->id,
            'topic_id' => $topic->id,
            'type' => 'numeric',
            'difficulty' => 'easy',
            'language' => 'en',
            'source' => 'human',
            'content' => 'What is two plus two?',
            'correct_answer' => ['correct' => 4],
            'default_points' => 1,
            'status' => QuestionStatus::DRAFT,
        ]);
        Sanctum::actingAs($instructor, ['*']);

        $this->putJson("/api/questions/{$question->id}", $this->editPayload(['topic_id' => $topic->id]))->assertOk();

        $this->assertSame(0, UserNotification::query()->where('title', 'Question needs review')->count());
    }

    public function test_editing_a_rejected_question_before_resubmission_sends_zero_review_notifications(): void
    {
        $instructor = $this->instructor();
        $topic = $this->topic();
        $question = $this->aiDraft($instructor, $topic, ['status' => QuestionStatus::REJECTED]);
        Sanctum::actingAs($instructor, ['*']);

        $this->putJson("/api/questions/{$question->id}", $this->editPayload(['topic_id' => $topic->id]))->assertOk();

        $this->assertSame(0, UserNotification::query()->where('title', 'Question needs review')->count());
    }

    public function test_accept_generated_sends_exactly_one_review_notification(): void
    {
        $instructor = $this->instructor();
        $reviewer = $this->reviewer();
        $topic = $this->topic();
        $question = $this->aiDraft($instructor, $topic);
        Sanctum::actingAs($instructor, ['*']);

        $this->accept($question)->assertOk();

        $this->assertSame(1, UserNotification::query()->where('title', 'Question needs review')->count());
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $reviewer->id,
            'type' => 'approval',
            'title' => 'Question needs review',
        ]);
    }

    public function test_submit_for_review_sends_exactly_one_review_notification(): void
    {
        $instructor = $this->instructor();
        $reviewer = $this->reviewer();
        $topic = $this->topic();
        $question = Question::create([
            'created_by' => $instructor->id,
            'topic_id' => $topic->id,
            'type' => 'numeric',
            'difficulty' => 'easy',
            'language' => 'en',
            'source' => 'human',
            'content' => 'What is two plus two?',
            'correct_answer' => ['correct' => 4],
            'default_points' => 1,
            'status' => QuestionStatus::DRAFT,
        ]);
        Sanctum::actingAs($instructor, ['*']);

        $this->postJson("/api/questions/{$question->id}/submit-review")->assertOk();

        $this->assertSame(1, UserNotification::query()->where('title', 'Question needs review')->count());
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $reviewer->id,
            'type' => 'approval',
            'title' => 'Question needs review',
        ]);
    }

    public function test_double_accept_generated_does_not_duplicate_the_review_notification(): void
    {
        $instructor = $this->instructor();
        $this->reviewer(); // a real recipient must exist for the count below to be meaningful
        $topic = $this->topic();
        $question = $this->aiDraft($instructor, $topic);
        Sanctum::actingAs($instructor, ['*']);

        $this->accept($question)->assertOk();
        $this->accept($question)->assertStatus(409);

        $this->assertSame(1, UserNotification::query()->where('title', 'Question needs review')->count());
    }

    public function test_double_submit_for_review_does_not_duplicate_the_review_notification(): void
    {
        $instructor = $this->instructor();
        $this->reviewer(); // a real recipient must exist for the count below to be meaningful
        $topic = $this->topic();
        $question = Question::create([
            'created_by' => $instructor->id,
            'topic_id' => $topic->id,
            'type' => 'numeric',
            'difficulty' => 'easy',
            'language' => 'en',
            'source' => 'human',
            'content' => 'What is two plus two?',
            'correct_answer' => ['correct' => 4],
            'default_points' => 1,
            'status' => QuestionStatus::DRAFT,
        ]);
        Sanctum::actingAs($instructor, ['*']);

        $this->postJson("/api/questions/{$question->id}/submit-review")->assertOk();
        // Second call: policy already blocks it (status is no longer draft/rejected).
        $this->postJson("/api/questions/{$question->id}/submit-review")->assertForbidden();

        $this->assertSame(1, UserNotification::query()->where('title', 'Question needs review')->count());
    }

    public function test_editing_an_in_review_question_by_academic_does_not_send_a_new_review_notification(): void
    {
        $academic = $this->academic();
        $topic = $this->topic();
        $question = $this->aiDraft($academic, $topic, ['status' => QuestionStatus::IN_REVIEW]);
        Sanctum::actingAs($academic, ['*']);

        $this->putJson("/api/questions/{$question->id}", $this->editPayload(['topic_id' => $topic->id]))->assertOk();

        $this->assertSame(0, UserNotification::query()->where('title', 'Question needs review')->count());
    }

    public function test_governance_approve_and_reject_notifications_remain_unchanged(): void
    {
        $instructor = $this->instructor();
        $reviewer = $this->reviewer();
        $topic = $this->topic();
        $question = $this->aiDraft($instructor, $topic, ['status' => QuestionStatus::IN_REVIEW]);
        Sanctum::actingAs($reviewer, ['*']);

        $this->postJson("/api/questions/{$question->id}/review", ['decision' => 'approve'])->assertOk();

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $instructor->id,
            'type' => 'approval',
            'title' => 'Question approved',
        ]);
        // The pre-review "needs review" notification must not have been
        // re-sent by this decision.
        $this->assertSame(0, UserNotification::query()->where('title', 'Question needs review')->count());
    }

    // ==================== N: assessment-generation regression, in this file too ====================

    /**
     * Assessment Builder AI generation Phase 1: this test previously guarded
     * that AiQuestionGenerationController was UNAFFECTED by the direct
     * Question Bank draft-first change (that phase's scope explicitly
     * excluded Assessment Builder generation). Assessment Builder generation
     * has now itself adopted the same draft-first / generation-acceptance
     * workflow, so the assertion below is updated to match — it now proves
     * parity with the direct-generation path (draft on import, in_review
     * only after the generating user's own acceptGenerated() call) instead
     * of proving the two paths still differed.
     */
    public function test_assessment_driven_generation_now_imports_as_draft_like_direct_generation(): void
    {
        config(['question_bank.enabled' => true, 'question_bank.base_url' => 'http://qb.test:8002']);
        $diploma = AcademicNode::query()->create(['level' => 'diploma', 'title' => 'AI', 'status' => 'active']);
        $topic = Topic::query()->create([
            'name' => 'Assessment Topic', 'diploma_node_id' => $diploma->id,
            'kind' => 'topic', 'status' => 'active', 'display_order' => 1,
        ]);
        DB::table('modules')->insert(['diploma_id' => 'ai', 'module_id' => 1, 'module_name' => 'Assessment Topic', 'updated_at' => now()]);

        $academic = $this->academic();
        Sanctum::actingAs($academic, ['*']);

        $assessment = \App\Models\Assessment::query()->create([
            'created_by' => $academic->id,
            'title' => 'Regression Exam',
            'type' => 'course_exam',
            'status' => 'draft',
            'is_graded' => true,
            'attempt_limit' => 1,
            'duration_minutes' => 30,
            'form_count' => 1,
        ]);
        $blueprint = $assessment->blueprint()->create(['total_marks' => 1]);
        $blueprint->rows()->create(['topic_id' => $topic->id, 'weight_percentage' => 100, 'easy_count' => 1, 'medium_count' => 0, 'hard_count' => 0]);
        $blueprint->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => 1]);

        Http::fake(['*/api/question-bank/generate' => Http::response([
            'status' => 'success',
            'questions' => [[
                'id' => 'assess-q-1', 'module_id' => '1', 'session_id' => 'all',
                'type' => 'mcq', 'difficulty' => 'easy', 'mark' => 1,
                'question_text' => 'Assessment Q?', 'answer' => 'Alpha', 'options' => ['Alpha', 'Beta', 'Gamma'],
            ]],
        ], 201)]);

        $this->postJson("/api/assessments/{$assessment->id}/generate-questions")->assertStatus(201);

        $imported = Question::query()->where('ai_question_id', 'assess-q-1')->firstOrFail();
        $this->assertSame('draft', $imported->status->value, 'Assessment Builder generation must persist DRAFT, matching direct Question Bank generation.');
        $this->assertSame('ai', $imported->source->value);

        // Generation acceptance (reused, unmodified acceptGenerated()) still
        // moves it to in_review, exactly like the direct-generation path.
        $this->postJson("/api/questions/{$imported->id}/accept-generated")
            ->assertOk()
            ->assertJsonPath('data.status', 'in_review');
        $this->assertSame('in_review', $imported->fresh()->status->value);
    }
}
