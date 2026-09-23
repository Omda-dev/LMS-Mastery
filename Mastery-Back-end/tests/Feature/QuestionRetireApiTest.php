<?php

namespace Tests\Feature;

use App\Enums\QuestionStatus;
use App\Enums\RoleEnum;
use App\Models\Assessment;
use App\Models\Question;
use App\Models\Topic;
use App\Models\User;
use App\Services\Assessment\DeterministicAssemblyService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Phase QB-UX-1/2 Parts C-F: single Retire, bulk Retire, their authorization
 * (Academic Administrator only — never Instructor, Content Reviewer, or
 * System Administrator), the retired-specific reopen() narrowing, and the
 * durable QuestionReview audit trail both actions now write.
 */
class QuestionRetireApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class, RolePermissionSeeder::class]);
    }

    // --- Single retire -----------------------------------------------

    public function test_academic_administrator_can_retire_an_approved_question(): void
    {
        [$admin, $topic] = $this->adminAndTopic();
        $question = $this->question($admin, $topic, QuestionStatus::APPROVED);
        Sanctum::actingAs($admin, ['*']);

        $this->postJson("/api/questions/{$question->id}/retire")
            ->assertOk()
            ->assertJsonPath('data.status', 'retired');

        // Status-only mutation: the row remains, every other field is untouched.
        // Raw DB assertion uses question_bank's real column name
        // (question_text), not the Model's content accessor.
        $this->assertDatabaseHas('question_bank', [
            'id' => $question->id,
            'status' => 'retired',
            'question_text' => $question->content,
            'topic_id' => $question->topic_id,
            'type' => $question->type->value,
        ]);
        $this->assertSame(1, Question::query()->where('id', $question->id)->count(), 'the row must remain — no hard delete');
    }

    public function test_retiring_an_already_retired_question_is_rejected_not_silently_ok(): void
    {
        [$admin, $topic] = $this->adminAndTopic();
        $question = $this->question($admin, $topic, QuestionStatus::RETIRED);
        Sanctum::actingAs($admin, ['*']);

        $this->postJson("/api/questions/{$question->id}/retire")->assertStatus(409);
    }

    public function test_single_retire_writes_audit_history(): void
    {
        [$admin, $topic] = $this->adminAndTopic();
        $question = $this->question($admin, $topic, QuestionStatus::APPROVED);
        Sanctum::actingAs($admin, ['*']);

        $this->postJson("/api/questions/{$question->id}/retire")->assertOk();

        $this->assertDatabaseHas('question_reviews', [
            'question_id' => $question->id,
            'reviewer_id' => $admin->id,
            'action' => 'retired',
            'from_status' => 'approved',
            'to_status' => 'retired',
        ]);
    }

    public function test_instructor_cannot_retire(): void
    {
        $instructor = User::factory()->create();
        $instructor->assignRole(RoleEnum::INSTRUCTOR->value);
        $topic = Topic::create(['name' => 'Retire Authz Topic']);
        $question = $this->question($instructor, $topic, QuestionStatus::APPROVED);
        Sanctum::actingAs($instructor, ['*']);

        $this->postJson("/api/questions/{$question->id}/retire")->assertForbidden();
        $this->assertDatabaseHas('question_bank', ['id' => $question->id, 'status' => 'approved']);
    }

    public function test_content_reviewer_cannot_retire(): void
    {
        [$admin, $topic] = $this->adminAndTopic();
        $question = $this->question($admin, $topic, QuestionStatus::APPROVED);
        $reviewer = User::factory()->create();
        $reviewer->assignRole(RoleEnum::CONTENT_REVIEWER->value);
        Sanctum::actingAs($reviewer, ['*']);

        $this->postJson("/api/questions/{$question->id}/retire")->assertForbidden();
        $this->assertDatabaseHas('question_bank', ['id' => $question->id, 'status' => 'approved']);
    }

    public function test_system_administrator_cannot_retire(): void
    {
        [$admin, $topic] = $this->adminAndTopic();
        $question = $this->question($admin, $topic, QuestionStatus::APPROVED);
        $systemAdmin = User::factory()->create();
        $systemAdmin->assignRole(RoleEnum::SYSTEM_ADMINISTRATOR->value);
        Sanctum::actingAs($systemAdmin, ['*']);

        $this->postJson("/api/questions/{$question->id}/retire")->assertForbidden();
        $this->assertDatabaseHas('question_bank', ['id' => $question->id, 'status' => 'approved']);
    }

    // --- Bulk retire ---------------------------------------------------

    public function test_bulk_retire_succeeds_and_retires_every_question(): void
    {
        [$admin, $topic] = $this->adminAndTopic();
        $a = $this->question($admin, $topic, QuestionStatus::APPROVED);
        $b = $this->question($admin, $topic, QuestionStatus::APPROVED);
        Sanctum::actingAs($admin, ['*']);

        $response = $this->postJson('/api/questions/bulk-retire', ['question_ids' => [$a->id, $b->id]])
            ->assertOk();

        $this->assertEqualsCanonicalizing([$a->id, $b->id], $response->json('data.retired'));
        $this->assertSame(2, $response->json('data.count'));
        $this->assertDatabaseHas('question_bank', ['id' => $a->id, 'status' => 'retired']);
        $this->assertDatabaseHas('question_bank', ['id' => $b->id, 'status' => 'retired']);
    }

    public function test_bulk_retire_writes_one_audit_event_per_question(): void
    {
        [$admin, $topic] = $this->adminAndTopic();
        $a = $this->question($admin, $topic, QuestionStatus::APPROVED);
        $b = $this->question($admin, $topic, QuestionStatus::REJECTED);
        Sanctum::actingAs($admin, ['*']);

        $this->postJson('/api/questions/bulk-retire', ['question_ids' => [$a->id, $b->id]])->assertOk();

        $this->assertDatabaseHas('question_reviews', [
            'question_id' => $a->id, 'action' => 'retired', 'from_status' => 'approved', 'to_status' => 'retired',
        ]);
        $this->assertDatabaseHas('question_reviews', [
            'question_id' => $b->id, 'action' => 'retired', 'from_status' => 'rejected', 'to_status' => 'retired',
        ]);
    }

    public function test_bulk_retire_with_one_already_retired_question_mutates_nothing(): void
    {
        [$admin, $topic] = $this->adminAndTopic();
        $a = $this->question($admin, $topic, QuestionStatus::APPROVED);
        $alreadyRetired = $this->question($admin, $topic, QuestionStatus::RETIRED);
        Sanctum::actingAs($admin, ['*']);

        $this->postJson('/api/questions/bulk-retire', ['question_ids' => [$a->id, $alreadyRetired->id]])
            ->assertStatus(409);

        // Zero mutations: the eligible one must NOT have been retired either.
        $this->assertDatabaseHas('question_bank', ['id' => $a->id, 'status' => 'approved']);
        $this->assertDatabaseMissing('question_reviews', ['question_id' => $a->id]);
    }

    public function test_bulk_retire_with_a_nonexistent_id_mutates_nothing(): void
    {
        [$admin, $topic] = $this->adminAndTopic();
        $a = $this->question($admin, $topic, QuestionStatus::APPROVED);
        Sanctum::actingAs($admin, ['*']);

        $this->postJson('/api/questions/bulk-retire', ['question_ids' => [$a->id, (string) \Illuminate\Support\Str::uuid()]])
            ->assertStatus(422);

        $this->assertDatabaseHas('question_bank', ['id' => $a->id, 'status' => 'approved']);
    }

    public function test_bulk_retire_rejects_duplicate_ids(): void
    {
        [$admin, $topic] = $this->adminAndTopic();
        $a = $this->question($admin, $topic, QuestionStatus::APPROVED);
        Sanctum::actingAs($admin, ['*']);

        $this->postJson('/api/questions/bulk-retire', ['question_ids' => [$a->id, $a->id]])
            ->assertStatus(422)
            ->assertJsonValidationErrors('question_ids.0');

        $this->assertDatabaseHas('question_bank', ['id' => $a->id, 'status' => 'approved']);
    }

    public function test_bulk_retire_rejects_empty_array(): void
    {
        [$admin] = $this->adminAndTopic();
        Sanctum::actingAs($admin, ['*']);

        $this->postJson('/api/questions/bulk-retire', ['question_ids' => []])
            ->assertStatus(422)
            ->assertJsonValidationErrors('question_ids');
    }

    public function test_unauthorized_bulk_retire_mutates_nothing(): void
    {
        [$admin, $topic] = $this->adminAndTopic();
        $a = $this->question($admin, $topic, QuestionStatus::APPROVED);
        $instructor = User::factory()->create();
        $instructor->assignRole(RoleEnum::INSTRUCTOR->value);
        Sanctum::actingAs($instructor, ['*']);

        $this->postJson('/api/questions/bulk-retire', ['question_ids' => [$a->id]])->assertForbidden();

        $this->assertDatabaseHas('question_bank', ['id' => $a->id, 'status' => 'approved']);
        $this->assertDatabaseMissing('question_reviews', ['question_id' => $a->id]);
    }

    public function test_academic_administrator_can_bulk_retire(): void
    {
        [$admin, $topic] = $this->adminAndTopic();
        $a = $this->question($admin, $topic, QuestionStatus::APPROVED);
        Sanctum::actingAs($admin, ['*']);

        $this->postJson('/api/questions/bulk-retire', ['question_ids' => [$a->id]])->assertOk();
    }

    // --- Reopen-from-retired governance ---------------------------------

    public function test_academic_administrator_can_reopen_a_retired_question(): void
    {
        [$admin, $topic] = $this->adminAndTopic();
        $question = $this->question($admin, $topic, QuestionStatus::RETIRED);
        Sanctum::actingAs($admin, ['*']);

        $this->postJson("/api/questions/{$question->id}/reopen")
            ->assertOk()
            ->assertJsonPath('data.status', 'in_review');

        // Never retired -> approved directly.
        $this->assertDatabaseHas('question_bank', ['id' => $question->id, 'status' => 'in_review']);
    }

    public function test_content_reviewer_cannot_reopen_a_retired_question(): void
    {
        [$admin, $topic] = $this->adminAndTopic();
        $question = $this->question($admin, $topic, QuestionStatus::RETIRED);
        $reviewer = User::factory()->create();
        $reviewer->assignRole(RoleEnum::CONTENT_REVIEWER->value);
        Sanctum::actingAs($reviewer, ['*']);

        $this->postJson("/api/questions/{$question->id}/reopen")->assertForbidden();
        $this->assertDatabaseHas('question_bank', ['id' => $question->id, 'status' => 'retired']);
    }

    public function test_content_reviewer_can_still_reopen_a_rejected_question(): void
    {
        // Existing governance for non-retired statuses must remain unchanged.
        [$admin, $topic] = $this->adminAndTopic();
        $question = $this->question($admin, $topic, QuestionStatus::REJECTED);
        $reviewer = User::factory()->create();
        $reviewer->assignRole(RoleEnum::CONTENT_REVIEWER->value);
        Sanctum::actingAs($reviewer, ['*']);

        $this->postJson("/api/questions/{$question->id}/reopen")
            ->assertOk()
            ->assertJsonPath('data.status', 'in_review');
    }

    // --- Assembly safety (Part Q / QB-UX-0N) -----------------------------

    public function test_a_retired_question_is_excluded_from_bank_readiness(): void
    {
        [$admin, $topic] = $this->adminAndTopic();
        $question = $this->question($admin, $topic, QuestionStatus::APPROVED);
        Sanctum::actingAs($admin, ['*']);

        $before = $this->getJson('/api/bank/readiness')->assertOk();
        $this->assertTrue(collect($before->json('data.items'))->contains(fn ($row) => $row['topic_id'] === $topic->id));

        $this->postJson("/api/questions/{$question->id}/retire")->assertOk();

        $after = $this->getJson('/api/bank/readiness')->assertOk();
        $this->assertFalse(collect($after->json('data.items'))->contains(fn ($row) => $row['topic_id'] === $topic->id), 'a retired question must no longer count toward approved readiness');
    }

    public function test_a_retired_question_is_excluded_from_future_assembly_selection(): void
    {
        // DeterministicAssemblyService itself is PROTECTED and untouched —
        // this test only calls its existing public assemble(), it never
        // modifies the service.
        [$admin, $topic] = $this->adminAndTopic();
        $this->question($admin, $topic, QuestionStatus::APPROVED); // the only approved question in this topic/difficulty cell
        $assessment = Assessment::create([
            'title' => 'Retire Safety Exam', 'type' => 'course_exam', 'form_count' => 1,
            'randomize_item_order' => true, 'randomize_option_order' => true,
            'duration_minutes' => 30, 'attempt_limit' => 1,
            'result_selection_rule' => 'highest', 'result_release_mode' => 'manual',
            'created_by' => $admin->id, 'is_graded' => true, 'status' => 'draft',
        ]);
        $blueprint = $assessment->blueprint()->create(['total_marks' => 1]);
        $blueprint->rows()->create(['topic_id' => $topic->id, 'easy_count' => 1, 'medium_count' => 0, 'hard_count' => 0]);
        $blueprint->typeCounts()->create(['question_type' => 'numeric', 'item_count' => 1]);

        // Retire the only eligible question before assembly ever runs.
        $onlyQuestion = Question::query()->where('topic_id', $topic->id)->firstOrFail();
        Sanctum::actingAs($admin, ['*']);
        $this->postJson("/api/questions/{$onlyQuestion->id}/retire")->assertOk();

        try {
            app(DeterministicAssemblyService::class)->assemble($assessment->fresh(), $admin, [
                'audience_key' => 'retire-safety', 'form_count' => 1, 'seed' => 1,
                'randomize_item_order' => true, 'randomize_option_order' => true,
            ]);
            $this->fail('Expected a bank gap now that the only eligible question is retired.');
        } catch (\App\Exceptions\BankGapException $exception) {
            $this->assertSame($topic->name, $exception->details['topic']);
            $this->assertSame('easy', $exception->details['difficulty']);
        }
    }

    public function test_retiring_a_question_does_not_alter_an_already_frozen_assessment_form(): void
    {
        [$admin, $topic] = $this->adminAndTopic();
        $question = $this->question($admin, $topic, QuestionStatus::APPROVED);
        $assessment = Assessment::create([
            'title' => 'Frozen Form Safety Exam', 'type' => 'course_exam', 'form_count' => 1,
            'randomize_item_order' => true, 'randomize_option_order' => true,
            'duration_minutes' => 30, 'attempt_limit' => 1,
            'result_selection_rule' => 'highest', 'result_release_mode' => 'manual',
            'created_by' => $admin->id, 'is_graded' => true, 'status' => 'draft',
        ]);
        $blueprint = $assessment->blueprint()->create(['total_marks' => 1]);
        $blueprint->rows()->create(['topic_id' => $topic->id, 'easy_count' => 1, 'medium_count' => 0, 'hard_count' => 0]);
        $blueprint->typeCounts()->create(['question_type' => 'numeric', 'item_count' => 1]);

        $result = app(DeterministicAssemblyService::class)->assemble($assessment->fresh(), $admin, [
            'audience_key' => 'frozen-form-safety', 'form_count' => 1, 'seed' => 7,
            'randomize_item_order' => true, 'randomize_option_order' => true,
        ]);
        $formQuestion = $result['forms']->first()->formQuestions->first();
        $snapshotBefore = $formQuestion->question_snapshot;

        Sanctum::actingAs($admin, ['*']);
        $this->postJson("/api/questions/{$question->id}/retire")->assertOk();

        $formQuestion->refresh();
        $this->assertSame($snapshotBefore, $formQuestion->question_snapshot, 'a frozen form snapshot must be unaffected by a later retire');
        $this->assertSame('approved', $formQuestion->question_snapshot['status'], 'the snapshot keeps the status it had at assembly time, not the question\'s current status');
    }

    private function adminAndTopic(): array
    {
        $admin = User::factory()->create();
        $admin->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);
        $topic = Topic::create(['name' => 'Retire Topic']);

        return [$admin, $topic];
    }

    private function question(User $creator, Topic $topic, QuestionStatus $status): Question
    {
        return Question::create([
            'created_by' => $creator->id,
            'topic_id' => $topic->id,
            'type' => 'numeric',
            'difficulty' => 'easy',
            'language' => 'en',
            'source' => 'human',
            'content' => 'What is two plus two?',
            'correct_answer' => ['correct' => 4],
            'default_points' => 1,
            'status' => $status,
        ]);
    }
}
