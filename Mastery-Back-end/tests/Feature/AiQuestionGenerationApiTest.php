<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\AcademicNode;
use App\Models\AcademicScopeAssignment;
use App\Models\Assessment;
use App\Models\AssessmentBlueprint;
use App\Models\Question;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AiQuestionGenerationApiTest extends TestCase
{
    use RefreshDatabase;

    private AcademicNode $diploma;

    private Topic $topic;

    protected function setUp(): void
    {
        parent::setUp();
        config(['question_bank.enabled' => true, 'question_bank.base_url' => 'http://qb.test:8002']);

        $this->diploma = AcademicNode::query()->create(['level' => 'diploma', 'title' => 'AI', 'status' => 'active']);
        $this->topic = Topic::query()->create([
            'name' => 'Generative AI Overview',
            'diploma_node_id' => $this->diploma->id,
            'kind' => 'topic',
            'status' => 'active',
            'display_order' => 1,
        ]);

        \Illuminate\Support\Facades\DB::table('modules')->insert([
            'diploma_id' => 'ai', 'module_id' => 1, 'module_name' => 'Generative AI Overview', 'updated_at' => now(),
        ]);
        \Illuminate\Support\Facades\DB::table('sessions_chatbot')->insert([
            'diploma_id' => 'ai', 'module_id' => 1, 'session_id' => '1_0', 'session_name' => 'Intro', 'updated_at' => now(),
        ]);
    }

    // ---- fixtures ---------------------------------------------------------

    private function instructor(bool $scoped = true): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::INSTRUCTOR->value);
        if ($scoped) {
            AcademicScopeAssignment::query()->create([
                'user_id' => $user->id,
                'diploma_node_id' => $this->diploma->id,
                'group_id' => null,
            ]);
        }

        return $user;
    }

    private function gradedAssessment(User $creator, array $typeCounts = null): Assessment
    {
        $assessment = Assessment::query()->create([
            'title' => 'Course Exam',
            'type' => 'course_exam',
            'form_count' => 1,
            'randomize_item_order' => true,
            'randomize_option_order' => true,
            'duration_minutes' => 60,
            'attempt_limit' => 1,
            'result_selection_rule' => 'highest',
            'result_release_mode' => 'manual',
            'created_by' => $creator->id,
            'is_graded' => true,
            'status' => 'draft',
        ]);

        $blueprint = AssessmentBlueprint::query()->create(['assessment_id' => $assessment->id, 'total_marks' => 20]);
        $blueprint->rows()->create([
            'topic_id' => $this->topic->id,
            'easy_count' => 2,
            'medium_count' => 1,
            'hard_count' => 1,
            'session_ids' => ['1_0'],
        ]);
        foreach ($typeCounts ?? ['single_choice' => 3, 'true_false' => 1] as $type => $count) {
            $blueprint->typeCounts()->create(['question_type' => $type, 'item_count' => $count]);
        }

        return $assessment;
    }

    private function fakeQb(array $questions, int $status = 201): void
    {
        Http::fake([
            '*/api/question-bank/generate' => Http::response([
                'status' => 'success',
                'total_generated' => count($questions),
                'questions' => $questions,
            ], $status),
        ]);
    }

    private function qbQuestion(array $overrides = []): array
    {
        return array_merge([
            'id' => 'qb-'.uniqid(),
            'module_id' => '1',
            'session_id' => '1_0',
            'type' => 'mcq',
            'difficulty' => 'easy',
            'mark' => 2,
            'question_text' => 'Which vectors does self-attention use?',
            'answer' => 'Alpha',
            'options' => ['Alpha', 'Beta', 'Gamma'],
            'explanation' => 'Grounded.',
            'status' => 'draft',
        ], $overrides);
    }

    private function generate(Assessment $assessment)
    {
        return $this->postJson("/api/assessments/{$assessment->id}/generate-questions");
    }

    // ---- authorization --------------------------------------------------

    public function test_a_student_cannot_generate(): void
    {
        $instructor = $this->instructor();
        $assessment = $this->gradedAssessment($instructor);

        $student = User::factory()->create();
        $student->assignRole(RoleEnum::STUDENT->value);
        Sanctum::actingAs($student, ['*']);

        $this->generate($assessment)->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_a_content_reviewer_cannot_generate(): void
    {
        $instructor = $this->instructor();
        $assessment = $this->gradedAssessment($instructor);

        $reviewer = User::factory()->create();
        $reviewer->assignRole(RoleEnum::CONTENT_REVIEWER->value);
        Sanctum::actingAs($reviewer, ['*']);

        $this->generate($assessment)->assertForbidden();
    }

    public function test_an_instructor_cannot_generate_for_another_instructors_assessment(): void
    {
        $owner = $this->instructor();
        $assessment = $this->gradedAssessment($owner);

        $other = $this->instructor();
        Sanctum::actingAs($other, ['*']);

        $this->generate($assessment)->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_an_unscoped_instructor_cannot_generate(): void
    {
        $instructor = $this->instructor(scoped: false);
        $assessment = $this->gradedAssessment($instructor);
        Sanctum::actingAs($instructor, ['*']);

        $this->generate($assessment)
            ->assertStatus(403)
            ->assertJsonPath('errors.reason', 'unauthorized_diploma');
        Http::assertNothingSent();
    }

    public function test_a_scoped_instructor_can_generate_within_their_diploma(): void
    {
        $instructor = $this->instructor();
        $assessment = $this->gradedAssessment($instructor);
        Sanctum::actingAs($instructor, ['*']);
        $this->fakeQb([$this->qbQuestion(['id' => 'qb-1'])]);

        $this->generate($assessment)
            ->assertStatus(201)
            ->assertJsonPath('data.total_imported', 1);

        $this->assertSame(1, Question::query()->where('ai_question_id', 'qb-1')->count());
    }

    public function test_a_system_administrator_cannot_generate(): void
    {
        // AssessmentPolicy::update grants only Academic Administrator + the owning
        // Instructor; AssessmentAuthorizationTest::
        // test_system_administrator_cannot_manage_academic_assessments asserts a
        // System Administrator is Forbidden from managing academic assessments.
        $instructor = $this->instructor();
        $assessment = $this->gradedAssessment($instructor);

        $system = User::factory()->create();
        $system->assignRole(RoleEnum::SYSTEM_ADMINISTRATOR->value);
        Sanctum::actingAs($system, ['*']);

        $this->generate($assessment)->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_an_academic_administrator_can_generate(): void
    {
        $instructor = $this->instructor();
        $assessment = $this->gradedAssessment($instructor);

        $academic = User::factory()->create();
        $academic->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);
        Sanctum::actingAs($academic, ['*']);
        $this->fakeQb([$this->qbQuestion(['id' => 'qb-a1'])]);

        $this->generate($assessment)->assertStatus(201);
    }

    // ---- request payload ---------------------------------------------

    /**
     * Integration-audit Step 4: `question_type_counts` is now forwarded using
     * Laravel's own canonical QuestionType values directly — matching the AI
     * Question Bank's own documented contract (AI/QB
     * app/api/question_bank.py's DirectGenerationRequest.question_type_counts
     * example, and test_direct_generation_all_7_canonical_types_contract())
     * — instead of collapsing single_choice/multiple_response into one "mcq"
     * bucket, which lost the distinction between them.
     */
    public function test_request_maps_laravel_terms_to_the_ai_contract(): void
    {
        $instructor = $this->instructor();
        $assessment = $this->gradedAssessment($instructor, ['single_choice' => 2, 'multiple_response' => 1, 'true_false' => 1]);
        Sanctum::actingAs($instructor, ['*']);
        $this->fakeQb([$this->qbQuestion(['id' => 'qb-1'])]);

        $this->generate($assessment)->assertStatus(201);

        Http::assertSent(function ($request) use ($instructor) {
            $body = $request->data();

            return $request->url() === 'http://qb.test:8002/api/question-bank/generate'
                && $request->method() === 'POST'
                && $request->hasHeader('X-User-Id', (string) $instructor->id)
                && $body['diploma_id'] === 'ai'
                // medium_count 1 -> AI "normal": 1
                && $body['modules'][0]['normal'] === 1
                && $body['modules'][0]['easy'] === 2
                && $body['modules'][0]['hard'] === 1
                && $body['modules'][0]['module_id'] === '1'
                && $body['modules'][0]['session_ids'] === ['1_0']
                // canonical type names pass through unchanged — no more mcq collapsing
                && $body['question_type_counts'] === ['single_choice' => 2, 'multiple_response' => 1, 'true_false' => 1];
        });
    }

    /**
     * Integration-audit Step 4: `code` is no longer rejected at the request
     * builder — it is forwarded to the AI service as-is, matching its
     * documented `question_type_counts` contract. No execution/grading
     * behaviour changes: an imported code question still always falls to
     * manual review (GradingService::markForReview()), unchanged.
     */
    public function test_code_type_is_now_accepted_and_forwarded_to_the_ai_service(): void
    {
        $instructor = $this->instructor();
        $assessment = $this->gradedAssessment($instructor, ['single_choice' => 2, 'code' => 2]);
        Sanctum::actingAs($instructor, ['*']);
        $this->fakeQb([$this->qbQuestion(['id' => 'qb-code-1'])]);

        $this->generate($assessment)->assertStatus(201);

        // Concern 1 follow-up: generate() now also calls allocate-marks, so
        // more than one request may be sent — guard on the generate URL
        // first (short-circuit) rather than indexing every sent request's
        // body, which the allocate-marks request does not share a shape with.
        Http::assertSent(fn ($request) => $request->url() === 'http://qb.test:8002/api/question-bank/generate'
            && $request->data()['question_type_counts'] === ['single_choice' => 2, 'code' => 2]);
    }

    public function test_incomplete_blueprint_is_rejected_before_calling_the_service(): void
    {
        $instructor = $this->instructor();
        $assessment = $this->gradedAssessment($instructor, ['single_choice' => 99]); // != row item count
        Sanctum::actingAs($instructor, ['*']);

        $this->generate($assessment)
            ->assertStatus(422)
            ->assertJsonPath('errors.reason', 'incomplete_blueprint');
        Http::assertNothingSent();
    }

    public function test_unresolvable_topic_is_reported_before_calling_the_service(): void
    {
        $instructor = $this->instructor();
        $assessment = $this->gradedAssessment($instructor);
        // rename the topic so it no longer matches the ingested module
        $this->topic->update(['name' => 'Renamed away', 'display_order' => 0]);
        Sanctum::actingAs($instructor, ['*']);

        $this->generate($assessment)
            ->assertStatus(422)
            ->assertJsonPath('errors.reason', 'topic_resolution_failed');
        Http::assertNothingSent();
    }

    // ---- import behavior --------------------------------------------

    /**
     * Assessment Builder generation-acceptance Phase 1: generated questions
     * now persist as DRAFT (previously in_review) — the generating
     * Instructor/Academic must preview/edit/accept each one (see the
     * acceptance-workflow tests below) before it ever reaches governance.
     * Mirrors the direct Question Bank generation workflow exactly.
     */
    public function test_successful_response_imports_canonical_questions_as_ai_draft(): void
    {
        $instructor = $this->instructor();
        $assessment = $this->gradedAssessment($instructor);
        Sanctum::actingAs($instructor, ['*']);
        $this->fakeQb([
            $this->qbQuestion(['id' => 'qb-1', 'type' => 'mcq', 'difficulty' => 'normal', 'answer' => 'Alpha']),
            $this->qbQuestion(['id' => 'qb-2', 'type' => 'true_false', 'answer' => 'True', 'options' => []]),
        ]);

        $this->generate($assessment)
            ->assertStatus(201)
            ->assertJsonPath('data.total_imported', 2)
            ->assertJsonPath('data.total_skipped', 0);

        $q1 = Question::query()->where('ai_question_id', 'qb-1')->firstOrFail();
        $this->assertSame('ai', $q1->source->value);
        $this->assertSame('draft', $q1->status->value);
        $this->assertNotSame('approved', $q1->status->value);
        $this->assertNull($q1->reviewed_by);
        $this->assertNull($q1->reviewed_at);
        $this->assertSame('medium', $q1->difficulty->value);   // AI "normal" -> "medium"
        $this->assertSame('single_choice', $q1->type->value);
        $this->assertSame($this->topic->id, $q1->topic_id);
        $this->assertSame((int) $instructor->id, (int) $q1->created_by);

        $q2 = Question::query()->where('ai_question_id', 'qb-2')->firstOrFail();
        $this->assertSame('true_false', $q2->type->value);
        $this->assertSame(['correct' => true], $q2->correct_answer);
        $this->assertSame('draft', $q2->status->value);
    }

    /**
     * Generation-acceptance Phase 1: an unaccepted generated draft must be
     * invisible to governance review; accepting it (the existing, reused
     * QuestionController::acceptGenerated()) is what makes it appear.
     */
    public function test_generated_draft_does_not_appear_in_the_review_queue_until_accepted(): void
    {
        $instructor = $this->instructor();
        $assessment = $this->gradedAssessment($instructor);
        Sanctum::actingAs($instructor, ['*']);
        $this->fakeQb([$this->qbQuestion(['id' => 'qb-q'])]);
        $this->generate($assessment)->assertStatus(201);
        $q = Question::query()->where('ai_question_id', 'qb-q')->firstOrFail();
        $this->assertSame('draft', $q->status->value);

        $reviewer = User::factory()->create();
        $reviewer->assignRole(RoleEnum::CONTENT_REVIEWER->value);
        Sanctum::actingAs($reviewer, ['*']);

        $idsBefore = collect($this->getJson('/api/question-reviews?status=in_review')->assertOk()->json('data.items'))
            ->pluck('id');
        $this->assertFalse($idsBefore->contains($q->id), 'An unaccepted generated draft must not appear in the review queue.');

        // The generating instructor accepts it — reused, unmodified acceptGenerated().
        Sanctum::actingAs($instructor, ['*']);
        $this->postJson("/api/questions/{$q->id}/accept-generated")
            ->assertOk()
            ->assertJsonPath('data.status', 'in_review');

        Sanctum::actingAs($reviewer, ['*']);
        $idsAfter = collect($this->getJson('/api/question-reviews?status=in_review')->assertOk()->json('data.items'))
            ->pluck('id');
        $this->assertTrue($idsAfter->contains($q->id), 'An accepted generated question must appear in the review queue.');
    }

    /**
     * The generating Instructor/Academic can edit their own generated draft
     * through the existing, unmodified QuestionController::update() — no new
     * endpoint, no broadened permission. Source stays immutable and the
     * question stays a draft (editing is not itself an acceptance).
     */
    public function test_creator_can_edit_a_generated_draft_question(): void
    {
        $instructor = $this->instructor();
        $assessment = $this->gradedAssessment($instructor);
        Sanctum::actingAs($instructor, ['*']);
        $this->fakeQb([$this->qbQuestion(['id' => 'qb-edit-1', 'answer' => 'Alpha'])]);
        $this->generate($assessment)->assertStatus(201);
        $q = Question::query()->where('ai_question_id', 'qb-edit-1')->firstOrFail();
        $this->assertSame('draft', $q->status->value);

        $payload = [
            'text' => 'Edited by the generating instructor',
            'type' => 'single_choice',
            'topic_id' => $this->topic->id,
            'difficulty' => 'medium',
            'marks' => 3,
            'language' => 'en',
            'explanation' => 'Edited explanation.',
            'answer' => ['options' => ['Alpha', 'Beta', 'Gamma'], 'correct' => 'Beta'],
        ];

        $this->putJson("/api/questions/{$q->id}", $payload)
            ->assertOk()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.text', 'Edited by the generating instructor');

        $reloaded = $q->fresh();
        $this->assertSame('Edited by the generating instructor', $reloaded->content);
        $this->assertSame('draft', $reloaded->status->value);
        $this->assertSame('ai', $reloaded->source->value);
    }

    /**
     * Acceptance is the reused, unmodified draft -> in_review transition —
     * never sets reviewed_by/reviewed_at (those remain exclusively
     * governance's own fields, written only by QuestionReviewController::decide()).
     */
    public function test_creator_can_accept_a_generated_draft_and_it_moves_to_in_review_without_reviewed_fields(): void
    {
        $instructor = $this->instructor();
        $assessment = $this->gradedAssessment($instructor);
        Sanctum::actingAs($instructor, ['*']);
        $this->fakeQb([$this->qbQuestion(['id' => 'qb-accept-1'])]);
        $this->generate($assessment)->assertStatus(201);
        $q = Question::query()->where('ai_question_id', 'qb-accept-1')->firstOrFail();

        $this->postJson("/api/questions/{$q->id}/accept-generated")
            ->assertOk()
            ->assertJsonPath('data.status', 'in_review');

        $reloaded = $q->fresh();
        $this->assertSame('in_review', $reloaded->status->value);
        $this->assertNull($reloaded->reviewed_by);
        $this->assertNull($reloaded->reviewed_at);
    }

    public function test_first_generation_imports_the_ai_question_id_as_draft(): void
    {
        $instructor = $this->instructor();
        $assessment = $this->gradedAssessment($instructor);
        Sanctum::actingAs($instructor, ['*']);
        $this->fakeQb([$this->qbQuestion(['id' => 'qb-new'])]);

        $this->generate($assessment)->assertStatus(201)->assertJsonPath('data.total_imported', 1);

        $q = Question::query()->where('ai_question_id', 'qb-new')->firstOrFail();
        $this->assertSame('ai', $q->source->value);
        $this->assertSame('draft', $q->status->value);
    }

    public function test_an_already_imported_ai_question_id_is_never_re_imported_or_mutated(): void
    {
        $instructor = $this->instructor();
        $assessment = $this->gradedAssessment($instructor);
        Sanctum::actingAs($instructor, ['*']);

        Http::fakeSequence('*/api/question-bank/generate')
            ->push(['status' => 'success', 'questions' => [
                $this->qbQuestion(['id' => 'qb-stable', 'question_text' => 'First text', 'difficulty' => 'easy', 'answer' => 'Alpha']),
            ]], 201)
            ->push(['status' => 'success', 'questions' => [
                // same id, everything else different
                $this->qbQuestion(['id' => 'qb-stable', 'question_text' => 'DIFFERENT text', 'difficulty' => 'hard', 'answer' => 'Gamma', 'mark' => 9]),
            ]], 201);

        $this->generate($assessment)->assertStatus(201);
        $first = Question::query()->where('ai_question_id', 'qb-stable')->firstOrFail();

        // second generation returns the same id -> no-op, reported as already_imported
        $second = $this->generate($assessment)
            ->assertStatus(200)
            ->assertJsonPath('data.total_imported', 0);
        $this->assertSame('already_imported', $second->json('data.skipped.0.reason'));
        $this->assertSame($first->id, $second->json('data.skipped.0.question_id'));

        // canonical row is unchanged
        $reloaded = $first->fresh();
        $this->assertSame(1, Question::query()->where('ai_question_id', 'qb-stable')->count());
        $this->assertSame('First text', $reloaded->content);
        $this->assertSame('easy', $reloaded->difficulty->value);
        $this->assertSame(['correct' => 'Alpha'], $reloaded->correct_answer);
        $this->assertSame(['Alpha', 'Beta', 'Gamma'], $reloaded->options);
        $this->assertEquals($first->mark, $reloaded->mark);
        $this->assertSame($first->topic_id, $reloaded->topic_id);
        $this->assertSame($first->updated_at->toIso8601String(), $reloaded->updated_at->toIso8601String());
    }

    public function test_regeneration_cannot_reset_an_approved_ai_question_to_in_review(): void
    {
        $instructor = $this->instructor();
        $assessment = $this->gradedAssessment($instructor);
        Sanctum::actingAs($instructor, ['*']);

        $this->fakeQb([$this->qbQuestion(['id' => 'qb-appr', 'difficulty' => 'normal', 'answer' => 'Beta'])]);
        $this->generate($assessment)->assertStatus(201);

        // move it through the real review lifecycle
        $q = Question::query()->where('ai_question_id', 'qb-appr')->firstOrFail();
        $q->update(['status' => \App\Enums\QuestionStatus::APPROVED, 'reviewed_by' => $instructor->id, 'reviewed_at' => now()]);
        $originalCorrect = $q->fresh()->correct_answer;
        $originalOptions = $q->fresh()->options;

        // regenerate the same id with different everything
        Sanctum::actingAs($instructor, ['*']);
        $this->fakeQb([$this->qbQuestion(['id' => 'qb-appr', 'difficulty' => 'hard', 'answer' => 'Gamma', 'question_text' => 'changed'])]);
        $this->generate($assessment)
            ->assertStatus(200)
            ->assertJsonPath('data.skipped.0.reason', 'already_imported')
            ->assertJsonPath('data.skipped.0.status', 'approved');

        $reloaded = $q->fresh();
        $this->assertSame('approved', $reloaded->status->value);       // NOT reset
        $this->assertSame('medium', $reloaded->difficulty->value);      // AI "normal" from the first import
        $this->assertSame($originalCorrect, $reloaded->correct_answer); // correct_answer unchanged
        $this->assertSame($originalOptions, $reloaded->options);        // options unchanged
        $this->assertNotSame('changed', $reloaded->content);
    }

    public function test_only_generation_acceptance_then_question_review_can_transition_an_imported_ai_questions_state(): void
    {
        $instructor = $this->instructor();
        $assessment = $this->gradedAssessment($instructor);
        Sanctum::actingAs($instructor, ['*']);
        $this->fakeQb([$this->qbQuestion(['id' => 'qb-gov'])]);
        $this->generate($assessment)->assertStatus(201);
        $q = Question::query()->where('ai_question_id', 'qb-gov')->firstOrFail();
        $this->assertSame('draft', $q->status->value);

        // regeneration never changes state, even while still a draft
        $this->fakeQb([$this->qbQuestion(['id' => 'qb-gov', 'difficulty' => 'hard'])]);
        $this->generate($assessment)->assertStatus(200);
        $this->assertSame('draft', $q->fresh()->status->value);

        // generation acceptance (the generating instructor) moves draft -> in_review
        $this->postJson("/api/questions/{$q->id}/accept-generated")->assertOk();
        $this->assertSame('in_review', $q->fresh()->status->value);

        // regeneration still never changes state once accepted
        $this->fakeQb([$this->qbQuestion(['id' => 'qb-gov', 'difficulty' => 'easy'])]);
        $this->generate($assessment)->assertStatus(200);
        $this->assertSame('in_review', $q->fresh()->status->value);

        // only the governance review route can approve/reject from here
        $reviewer = User::factory()->create();
        $reviewer->assignRole(RoleEnum::CONTENT_REVIEWER->value);
        Sanctum::actingAs($reviewer, ['*']);
        $this->postJson("/api/questions/{$q->id}/review", ['decision' => 'approve'])->assertOk();
        $this->assertSame('approved', $q->fresh()->status->value);
    }

    public function test_a_duplicated_item_in_one_response_does_not_duplicate_the_question(): void
    {
        $instructor = $this->instructor();
        $assessment = $this->gradedAssessment($instructor);
        Sanctum::actingAs($instructor, ['*']);
        $dup = $this->qbQuestion(['id' => 'qb-dup']);
        $this->fakeQb([$dup, $dup]);

        $this->generate($assessment)
            ->assertStatus(201)
            ->assertJsonPath('data.total_imported', 1)
            ->assertJsonPath('data.total_generated', 2);

        $this->assertSame(1, Question::query()->where('ai_question_id', 'qb-dup')->count());
    }

    public function test_malformed_questions_are_skipped_and_reported(): void
    {
        $instructor = $this->instructor();
        $assessment = $this->gradedAssessment($instructor);
        Sanctum::actingAs($instructor, ['*']);
        $this->fakeQb([
            $this->qbQuestion(['id' => 'ok-1', 'answer' => 'Alpha']),
            $this->qbQuestion(['id' => 'bad-diff', 'difficulty' => 'impossible']),
            $this->qbQuestion(['id' => 'bad-mcq', 'answer' => 'Not an option at all']),
            // Integration-audit Step 3: `type=coding` is now a supported,
            // mappable type (see QuestionBankQuestionMapperTest), so a
            // genuinely unrecognised type is used here instead to keep
            // covering the 'unsupported_type' skip reason.
            $this->qbQuestion(['id' => 'unsupported-1', 'type' => 'poll']),
        ]);

        $response = $this->generate($assessment)->assertStatus(201);
        $response->assertJsonPath('data.total_generated', 4);
        $response->assertJsonPath('data.total_imported', 1);
        $response->assertJsonPath('data.total_skipped', 3);

        $reasons = collect($response->json('data.skipped'))->pluck('reason')->all();
        $this->assertContains('unknown_difficulty', $reasons);
        $this->assertContains('unresolvable_answer', $reasons);
        $this->assertContains('unsupported_type', $reasons);
        $this->assertSame(1, Question::query()->where('source', 'ai')->count());
    }

    public function test_zero_importable_questions_returns_a_failure_with_counts(): void
    {
        $instructor = $this->instructor();
        $assessment = $this->gradedAssessment($instructor);
        Sanctum::actingAs($instructor, ['*']);
        $this->fakeQb([
            $this->qbQuestion(['id' => 'c1', 'type' => 'coding']),
            $this->qbQuestion(['id' => 'c2', 'difficulty' => 'nope']),
        ]);

        $this->generate($assessment)
            ->assertStatus(422)
            ->assertJsonPath('errors.reason', 'nothing_imported')
            ->assertJsonPath('errors.total_generated', 2)
            ->assertJsonPath('errors.total_imported', 0);

        $this->assertSame(0, Question::query()->where('source', 'ai')->count());
    }

    // ---- transport errors ------------------------------------------

    public function test_connection_failure_is_handled_safely_without_retry(): void
    {
        $instructor = $this->instructor();
        $assessment = $this->gradedAssessment($instructor);
        Sanctum::actingAs($instructor, ['*']);
        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;
            throw new ConnectionException('cURL error 7: Failed to connect to qb.test port 8002');
        });

        $this->generate($assessment)
            ->assertStatus(503)
            ->assertJsonPath('errors.reason', 'unreachable')
            ->assertJsonPath('message', 'The AI Question Bank service could not be reached. Try again shortly.');
        $this->assertSame(1, $calls, 'the POST must not be retried');
    }

    public function test_timeout_is_handled_safely_without_retry(): void
    {
        $instructor = $this->instructor();
        $assessment = $this->gradedAssessment($instructor);
        Sanctum::actingAs($instructor, ['*']);
        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;
            throw new ConnectionException('cURL error 28: Operation timed out after 300000 ms');
        });

        $this->generate($assessment)
            ->assertStatus(504)
            ->assertJsonPath('errors.reason', 'timeout');
        $this->assertSame(1, $calls, 'the POST must not be retried');
    }

    public function test_service_disabled_is_handled_safely(): void
    {
        config(['question_bank.enabled' => false]);
        $instructor = $this->instructor();
        $assessment = $this->gradedAssessment($instructor);
        Sanctum::actingAs($instructor, ['*']);

        $this->generate($assessment)
            ->assertStatus(503)
            ->assertJsonPath('errors.reason', 'disabled');
        Http::assertNothingSent();
    }

    public function test_upstream_5xx_never_leaks_the_fastapi_body(): void
    {
        $instructor = $this->instructor();
        $assessment = $this->gradedAssessment($instructor);
        Sanctum::actingAs($instructor, ['*']);
        Http::fake([
            '*/api/question-bank/generate' => Http::response(
                ['detail' => "Traceback (most recent call last): RuntimeError: Question Bank generation failed: boom"],
                500,
            ),
        ]);

        $response = $this->generate($assessment)
            ->assertStatus(502)
            ->assertJsonPath('errors.reason', 'bad_response');

        $this->assertStringNotContainsStringIgnoringCase('traceback', $response->getContent());
        $this->assertStringNotContainsStringIgnoringCase('runtimeerror', $response->getContent());
        Http::assertSentCount(1);
    }

    public function test_unreadable_response_body_is_handled_safely(): void
    {
        $instructor = $this->instructor();
        $assessment = $this->gradedAssessment($instructor);
        Sanctum::actingAs($instructor, ['*']);
        Http::fake(['*/api/question-bank/generate' => Http::response(['status' => 'success'], 200)]); // no `questions`

        $this->generate($assessment)
            ->assertStatus(502)
            ->assertJsonPath('errors.reason', 'invalid_payload');
    }

    public function test_post_generation_is_not_retried(): void
    {
        $instructor = $this->instructor();
        $assessment = $this->gradedAssessment($instructor);
        Sanctum::actingAs($instructor, ['*']);
        Http::fake(['*/api/question-bank/generate' => Http::response(['detail' => 'err'], 500)]);

        $this->generate($assessment)->assertStatus(502);
        Http::assertSentCount(1);
    }

    public function test_response_shape_is_laravel_owned_and_stable(): void
    {
        $instructor = $this->instructor();
        $assessment = $this->gradedAssessment($instructor);
        Sanctum::actingAs($instructor, ['*']);
        $this->fakeQb([
            $this->qbQuestion(['id' => 'qb-1', 'answer' => 'Alpha']),
            $this->qbQuestion(['id' => 'qb-bad', 'difficulty' => 'nope']),
        ]);

        $this->generate($assessment)
            ->assertStatus(201)
            ->assertJsonStructure([
                'success',
                'message',
                'data' => [
                    'total_requested',
                    'total_generated',
                    'total_imported',
                    'total_skipped',
                    'skipped',
                    'questions' => [['id', 'ai_question_id', 'text', 'type', 'difficulty', 'status', 'source']],
                ],
            ])
            ->assertJsonPath('data.questions.0.source', 'ai')
            ->assertJsonPath('data.questions.0.status', 'draft')
            ->assertJsonMissing(['traceback'])
            ->assertJsonPath('data.total_requested', 4);
    }

    // ==================== Marks-architecture audit: generation must never persist an assessment-specific allocation ====================

    /**
     * Marks-architecture fix: an earlier revision called the AI's
     * allocate-marks algorithm during generation and wrote its per-question
     * result onto each newly created Question's own `mark`/`default_points`.
     * That made an assessment-specific number (derived from THIS assessment's
     * blueprint total_marks) a permanent property of the shared Question
     * row — biasing every future assembly for every OTHER assessment that
     * reuses it too. This proves the revert: generation no longer calls
     * allocate-marks at all, and every imported question keeps the AI's own
     * per-question `mark` untouched, identical to every other import path.
     */
    public function test_generation_never_calls_allocate_marks_and_keeps_each_questions_own_ai_assigned_mark(): void
    {
        $instructor = $this->instructor();
        // Default gradedAssessment(): total_marks=20, easy=2, medium=1, hard=1 (4 items).
        $assessment = $this->gradedAssessment($instructor);
        Sanctum::actingAs($instructor, ['*']);

        Http::fake([
            '*/api/question-bank/generate' => Http::response([
                'status' => 'success',
                'total_generated' => 4,
                'questions' => [
                    $this->qbQuestion(['id' => 'mk-easy-1', 'difficulty' => 'easy', 'answer' => 'Alpha', 'mark' => 2]),
                    $this->qbQuestion(['id' => 'mk-easy-2', 'difficulty' => 'easy', 'answer' => 'Beta', 'mark' => 2]),
                    $this->qbQuestion(['id' => 'mk-normal-1', 'difficulty' => 'normal', 'answer' => 'Gamma', 'mark' => 4]),
                    $this->qbQuestion(['id' => 'mk-hard-1', 'difficulty' => 'hard', 'type' => 'true_false', 'answer' => 'True', 'options' => [], 'mark' => 6]),
                ],
            ], 201),
            // If generate() ever called allocate-marks again, this would be
            // the only fake response available and Http::assertNotSent()
            // below would catch it regardless.
            '*/api/question-bank/allocate-marks' => Http::response(['detail' => 'must not be called'], 500),
        ]);

        $this->generate($assessment)->assertStatus(201)->assertJsonPath('data.total_imported', 4);

        $byId = fn (string $id) => Question::query()->where('ai_question_id', $id)->firstOrFail();
        $this->assertEquals(2, (float) $byId('mk-easy-1')->mark);
        $this->assertEquals(2, (float) $byId('mk-easy-2')->mark);
        $this->assertEquals(4, (float) $byId('mk-normal-1')->mark);
        $this->assertEquals(6, (float) $byId('mk-hard-1')->mark);
        $this->assertEquals(2, (float) $byId('mk-easy-1')->default_points);

        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/allocate-marks'));
    }

    /**
     * "Do not overwrite manually-authored existing questions" — generation
     * must only ever create new rows, never touch a question that already
     * existed, regardless of that question's own bank-wide mark.
     */
    public function test_generation_never_touches_an_existing_manually_authored_questions_mark(): void
    {
        $instructor = $this->instructor();
        $assessment = $this->gradedAssessment($instructor);
        $existing = Question::create([
            'created_by' => $instructor->id,
            'topic_id' => $this->topic->id,
            'type' => 'single_choice',
            'difficulty' => 'easy',
            'language' => 'en',
            'source' => 'human',
            'content' => 'Pre-existing manually authored question',
            'options' => ['A', 'B'],
            'correct_answer' => ['correct' => 'A'],
            'mark' => 99,
            'default_points' => 99,
            'status' => 'approved',
        ]);
        Sanctum::actingAs($instructor, ['*']);

        Http::fake([
            '*/api/question-bank/generate' => Http::response([
                'status' => 'success',
                'total_generated' => 1,
                'questions' => [$this->qbQuestion(['id' => 'new-easy-1', 'difficulty' => 'easy', 'answer' => 'Alpha'])],
            ], 201),
        ]);

        $this->generate($assessment)->assertStatus(201);

        $this->assertEquals(99, (float) $existing->fresh()->mark);
    }
}
