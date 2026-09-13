<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Exceptions\BankGapException;
use App\Models\Assessment;
use App\Models\Attempt;
use App\Models\Question;
use App\Models\Student;
use App\Models\Topic;
use App\Models\User;
use App\Services\Assessment\DeterministicAssemblyService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AssessmentAssemblyApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class, RolePermissionSeeder::class]);
    }

    public function test_invalid_blueprint_is_rejected_and_cannot_be_published(): void
    {
        // UX-2B: Topic Weight is no longer a validated blueprint field — this
        // now exercises the genuinely still-functional invariant (row
        // difficulty counts must equal the type-count allocation) instead.
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'SQL Joins']);
        $assessment = $this->assessment($admin);
        Sanctum::actingAs($admin, ['*']);

        $this->putJson("/api/assessments/{$assessment->id}/blueprint", [
            'total_marks' => 2,
            'rows' => [[
                'topic_id' => $topic->id,
                'easy_count' => 0,
                'medium_count' => 2,
                'hard_count' => 0,
            ]],
            'type_counts' => [['question_type' => 'single_choice', 'item_count' => 3]],
        ])->assertUnprocessable()->assertJsonValidationErrors('type_counts');

        $this->postJson("/api/assessments/{$assessment->id}/publish")
            ->assertUnprocessable();
    }

    public function test_assembly_is_repeatable_approved_only_and_reports_named_gap(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'SQL Joins']);
        $assessment = $this->assessment($admin);
        foreach (['Question A', 'Question B'] as $content) {
            $this->question($admin, $topic, $content, 'approved');
        }
        $this->question($admin, $topic, 'Draft item', 'draft');
        $blueprint = $assessment->blueprint()->create(['total_marks' => 2]);
        $blueprint->rows()->create(['topic_id' => $topic->id, 'easy_count' => 0, 'medium_count' => 2, 'hard_count' => 0]);
        $blueprint->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => 2]);
        $options = ['audience_key' => 'local-test', 'form_count' => 2, 'seed' => 4242, 'randomize_item_order' => true, 'randomize_option_order' => true];
        $service = app(DeterministicAssemblyService::class);

        $first = $service->assemble($assessment, $admin, $options);
        $second = $service->assemble($assessment->fresh(), $admin, $options);

        $this->assertSame(2, $first['created']);
        $this->assertTrue($first['checks']['approved_only']);
        $this->assertTrue($first['checks']['same_total_marks']);
        $this->assertSame(0, $second['created']);
        $this->assertTrue($second['repeatable']);

        $blueprint->rows()->update(['medium_count' => 3]);
        $blueprint->typeCounts()->update(['item_count' => 3]);
        try {
            $service->assemble($assessment->fresh(), $admin, [...$options, 'seed' => 9898]);
            $this->fail('Expected a named Question Bank gap.');
        } catch (BankGapException $exception) {
            $this->assertSame('SQL Joins', $exception->details['topic']);
            $this->assertSame('medium', $exception->details['difficulty']);
            $this->assertSame(1, $exception->details['missing']);
        }
    }

    public function test_bank_readiness_and_frontend_aliases_are_wired(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'SQL Joins']);
        $this->question($admin, $topic, 'Approved item', 'approved');
        Sanctum::actingAs($admin, ['*']);

        $this->getJson('/api/bank/readiness')
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->getJson('/api/instructor/scope')
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->getJson('/api/instructor/materials')
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->getJson('/api/assessments/manage')
            ->assertOk()
            ->assertJsonPath('success', true);

        $assessment = $this->assessment($admin);
        $response = $this->postJson("/api/assessments/{$assessment->id}/forms/assemble", [
            'audience_key' => 'local-test',
            'form_count' => 1,
            'seed' => 1,
        ]);

        $this->assertNotSame(500, $response->status());
        $this->assertContains($response->status(), [409, 422]);
    }

    // ==================== Form Assembly readiness/helper-text feature ====================

    /**
     * Section 13.1: topic/difficulty pool gap, exercised via the real HTTP
     * assemble() endpoint (the existing gap test only calls the service
     * directly) — proves the structured `details` payload the frontend's
     * describeAssemblyFailure()/combinedGapRows() relies on is unchanged.
     */
    public function test_assemble_via_http_returns_structured_topic_difficulty_gap_details(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'SQL Joins']);
        $this->question($admin, $topic, 'Approved A', 'approved');
        $assessment = $this->assessment($admin);
        $blueprint = $assessment->blueprint()->create(['total_marks' => 4]);
        $blueprint->rows()->create(['topic_id' => $topic->id, 'easy_count' => 0, 'medium_count' => 2, 'hard_count' => 0]);
        $blueprint->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => 2]);
        Sanctum::actingAs($admin, ['*']);

        $this->postJson("/api/assessments/{$assessment->id}/assemble", [
            'audience_key' => 'local-test', 'form_count' => 1, 'seed' => 111,
        ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'bank_gap')
            ->assertJsonPath('details.topic', 'SQL Joins')
            ->assertJsonPath('details.difficulty', 'medium')
            ->assertJsonPath('details.missing', 1);
    }

    /**
     * Section 13.2: a type-only shortage — the topic/difficulty cell has
     * enough approved questions of ANY type, but zero of the required type.
     */
    public function test_assemble_via_http_returns_structured_type_only_gap_details(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'SQL Joins']);
        $this->question($admin, $topic, 'Approved TF 1', 'approved', 'true_false');
        $this->question($admin, $topic, 'Approved TF 2', 'approved', 'true_false');
        $assessment = $this->assessment($admin);
        $blueprint = $assessment->blueprint()->create(['total_marks' => 4]);
        $blueprint->rows()->create(['topic_id' => $topic->id, 'easy_count' => 0, 'medium_count' => 2, 'hard_count' => 0]);
        $blueprint->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => 2]);
        Sanctum::actingAs($admin, ['*']);

        $this->postJson("/api/assessments/{$assessment->id}/assemble", [
            'audience_key' => 'local-test', 'form_count' => 1, 'seed' => 222,
        ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'bank_gap')
            ->assertJsonPath('details.type', 'single_choice')
            ->assertJsonPath('details.topic', 'any')
            ->assertJsonPath('details.difficulty', 'any')
            ->assertJsonPath('details.missing', 2);
    }

    /**
     * Section 13.3: a genuinely inconsistent blueprint (mutated directly,
     * mirroring test_assembly_is_repeatable_approved_only_and_reports_named_gap's
     * own technique, past SaveBlueprintRequest's save-time validation) —
     * proves the raw BlueprintInspector requirement codes still reach the
     * response unchanged (the human-sentence mapping is client-side only).
     */
    public function test_assemble_via_http_reports_incomplete_blueprint_requirement_codes(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'SQL Joins']);
        $assessment = $this->assessment($admin);
        $blueprint = $assessment->blueprint()->create(['total_marks' => 4]);
        $blueprint->rows()->create(['topic_id' => $topic->id, 'easy_count' => 0, 'medium_count' => 2, 'hard_count' => 0]);
        $blueprint->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => 2]);
        $blueprint->typeCounts()->update(['item_count' => 3]); // now mismatches row items (2)
        Sanctum::actingAs($admin, ['*']);

        $this->postJson("/api/assessments/{$assessment->id}/assemble", [
            'audience_key' => 'local-test', 'form_count' => 1, 'seed' => 333,
        ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'bank_gap')
            ->assertJsonPath('details.reason', 'incomplete_blueprint')
            ->assertJsonPath('details.requirements.0', 'question_type_counts');
    }

    /**
     * Section 13.4: enough approved candidates exist for the one required
     * slot, but neither one's own mark equals the blueprint's exact total —
     * combinatorial exhaustion. Deliberately does NOT assert `details.topic`/
     * `details.type` — this failure mode's guessed fields are documented as
     * unreliable (see assessmentCoverage.js's describeAssemblyFailure()
     * docblock) and must never be relied upon, by the frontend or this test.
     */
    public function test_assemble_via_http_returns_bank_gap_for_combinatorial_exhaustion(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'SQL Joins']);
        $a = $this->question($admin, $topic, 'Approved A', 'approved');
        $a->update(['default_points' => 3]);
        $b = $this->question($admin, $topic, 'Approved B', 'approved');
        $b->update(['default_points' => 7]);
        $assessment = $this->assessment($admin);
        $blueprint = $assessment->blueprint()->create(['total_marks' => 10]);
        $blueprint->rows()->create(['topic_id' => $topic->id, 'easy_count' => 0, 'medium_count' => 1, 'hard_count' => 0]);
        $blueprint->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => 1]);
        Sanctum::actingAs($admin, ['*']);

        $this->postJson("/api/assessments/{$assessment->id}/assemble", [
            'audience_key' => 'local-test', 'form_count' => 1, 'seed' => 444,
        ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'bank_gap')
            ->assertJsonPath('details.missing', 1);
    }

    /**
     * Section 13.5: an assembled form with a real student Attempt against it
     * cannot be regenerated to satisfy a changed form_count.
     */
    public function test_assemble_via_http_reports_forms_in_use_when_attempts_exist(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'SQL Joins']);
        $this->question($admin, $topic, 'Approved A', 'approved');
        $this->question($admin, $topic, 'Approved B', 'approved');
        $assessment = $this->assessment($admin);
        $blueprint = $assessment->blueprint()->create(['total_marks' => 2]);
        $blueprint->rows()->create(['topic_id' => $topic->id, 'easy_count' => 0, 'medium_count' => 2, 'hard_count' => 0]);
        $blueprint->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => 2]);

        $service = app(DeterministicAssemblyService::class);
        $first = $service->assemble($assessment, $admin, [
            'audience_key' => 'local-test', 'form_count' => 1, 'seed' => 555,
        ]);
        $form = $first['forms']->first();

        $studentUser = User::factory()->create();
        $student = Student::query()->create([
            'user_id' => $studentUser->id,
            'external_id' => 'ASSEMBLY-TEST-' . $studentUser->id,
            'full_name' => 'Assembly Test Student',
            'status' => 'active',
        ]);
        Attempt::create([
            'assessment_id' => $assessment->id,
            'form_id' => $form->id,
            'student_id' => $student->id,
            'started_at' => now(),
            'state' => 'in_progress',
        ]);

        Sanctum::actingAs($admin, ['*']);
        // Same explicit seed (always honoured — AssemblySeedResolver) so the
        // locked form (seed 555000) falls inside this request's own lookup
        // range; requesting 2 forms instead of the existing 1 means the
        // existing set can neither be reused as-is nor regenerated.
        $this->postJson("/api/assessments/{$assessment->id}/assemble", [
            'audience_key' => 'local-test', 'form_count' => 2, 'seed' => 555,
        ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'bank_gap')
            ->assertJsonPath('details.reason', 'forms_in_use')
            ->assertJsonPath('details.message', 'Assembled forms already have student attempts and cannot be regenerated.');
    }

    /**
     * Section 13.6: the new, additive `pending_ai` readiness rows are
     * grouped by the same (topic, difficulty, type) dimensions as `items`,
     * with DRAFT and IN_REVIEW counted separately from each other.
     */
    public function test_readiness_includes_separate_ai_draft_and_in_review_grouped_counts(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'Electricity']);
        $this->aiQuestion($admin, $topic, 'draft', ['difficulty' => 'hard', 'type' => 'multiple_response']);
        $this->aiQuestion($admin, $topic, 'draft', ['difficulty' => 'hard', 'type' => 'multiple_response']);
        $this->aiQuestion($admin, $topic, 'in_review', ['difficulty' => 'hard', 'type' => 'multiple_response']);
        Sanctum::actingAs($admin, ['*']);

        $response = $this->getJson('/api/bank/readiness')->assertOk();
        $row = collect($response->json('data.pending_ai'))
            ->first(fn ($r) => $r['topic_id'] === $topic->id && $r['difficulty'] === 'hard' && $r['question_type'] === 'multiple_response');

        $this->assertNotNull($row, 'Expected a pending_ai row for this topic/difficulty/type.');
        $this->assertSame(2, $row['draft_count']);
        $this->assertSame(1, $row['in_review_count']);
    }

    /**
     * Section 13.7: rejected/retired/archived AI questions are not "on
     * their way" to filling a gap — they must never inflate pending_ai.
     * An APPROVED AI question is likewise excluded from pending_ai (it is
     * already counted in `items` instead).
     */
    public function test_rejected_retired_and_archived_ai_questions_are_not_counted_as_pending(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'Electricity']);
        $this->aiQuestion($admin, $topic, 'rejected', ['difficulty' => 'hard', 'type' => 'multiple_response']);
        $this->aiQuestion($admin, $topic, 'retired', ['difficulty' => 'hard', 'type' => 'multiple_response']);
        $this->aiQuestion($admin, $topic, 'archived', ['difficulty' => 'hard', 'type' => 'multiple_response']);
        $this->aiQuestion($admin, $topic, 'approved', ['difficulty' => 'hard', 'type' => 'multiple_response']);
        Sanctum::actingAs($admin, ['*']);

        $response = $this->getJson('/api/bank/readiness')->assertOk();
        $row = collect($response->json('data.pending_ai'))
            ->first(fn ($r) => $r['topic_id'] === $topic->id && $r['difficulty'] === 'hard' && $r['question_type'] === 'multiple_response');

        $this->assertNull($row, 'Rejected/retired/archived/approved AI questions must never appear in pending_ai.');
    }

    /**
     * Section 13.8: the pre-existing APPROVED-only `items` payload must be
     * byte-for-byte unaffected by the new pending_ai aggregation existing
     * alongside it.
     */
    public function test_approved_readiness_counts_are_unchanged_by_the_new_pending_ai_aggregation(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'SQL Joins']);
        $this->question($admin, $topic, 'Approved A', 'approved');
        $this->aiQuestion($admin, $topic, 'draft');
        $this->aiQuestion($admin, $topic, 'in_review');
        Sanctum::actingAs($admin, ['*']);

        $response = $this->getJson('/api/bank/readiness')->assertOk();
        $row = collect($response->json('data.items'))
            ->first(fn ($r) => $r['topic_id'] === $topic->id && $r['difficulty'] === 'medium' && $r['question_type'] === 'single_choice');

        $this->assertNotNull($row);
        $this->assertSame(1, $row['approved_count']);
    }

    /**
     * Section 13.9: DRAFT/IN_REVIEW AI questions — even many of them — never
     * become assembly-eligible. The APPROVED-only rule in
     * DeterministicAssemblyService is completely unchanged by this feature.
     */
    public function test_ai_draft_and_in_review_questions_are_not_assembly_eligible(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'SQL Joins']);
        $this->aiQuestion($admin, $topic, 'draft');
        $this->aiQuestion($admin, $topic, 'in_review');
        $assessment = $this->assessment($admin);
        $blueprint = $assessment->blueprint()->create(['total_marks' => 2]);
        $blueprint->rows()->create(['topic_id' => $topic->id, 'easy_count' => 0, 'medium_count' => 1, 'hard_count' => 0]);
        $blueprint->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => 1]);
        Sanctum::actingAs($admin, ['*']);

        $this->postJson("/api/assessments/{$assessment->id}/assemble", [
            'audience_key' => 'local-test', 'form_count' => 1, 'seed' => 888,
        ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'bank_gap')
            ->assertJsonPath('details.missing', 1);
    }

    private function academicAdmin(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);

        return $user;
    }

    private function assessment(User $creator): Assessment
    {
        return Assessment::create([
            ...$this->assessmentPayload(),
            'created_by' => $creator->id,
            'is_graded' => true,
            'status' => 'draft',
        ]);
    }

    private function assessmentPayload(): array
    {
        return [
            'title' => 'SQL Course Exam',
            'type' => 'course_exam',
            'form_count' => 2,
            'randomize_item_order' => true,
            'randomize_option_order' => true,
            'duration_minutes' => 45,
            'attempt_limit' => 1,
            'result_selection_rule' => 'highest',
            'result_release_mode' => 'manual',
        ];
    }

    private function question(User $creator, Topic $topic, string $content, string $status, string $type = 'single_choice'): Question
    {
        return Question::create([
            'created_by' => $creator->id,
            'topic_id' => $topic->id,
            'type' => $type,
            'difficulty' => 'medium',
            'language' => 'en',
            'source' => 'human',
            'content' => $content,
            'options' => ['A', 'B'],
            'correct_answer' => ['correct' => 'A'],
            'default_points' => 1,
            'status' => $status,
        ]);
    }

    /**
     * Form Assembly readiness/helper-text feature: an AI-sourced question at
     * an arbitrary status, for the pending_ai aggregation tests. Defaults
     * mirror question() above so both can share the same topic/difficulty/
     * type cell when a test wants that.
     *
     * @param  array{difficulty?: string, type?: string}  $overrides
     */
    private function aiQuestion(User $creator, Topic $topic, string $status, array $overrides = []): Question
    {
        return Question::create([
            'created_by' => $creator->id,
            'topic_id' => $topic->id,
            'type' => $overrides['type'] ?? 'single_choice',
            'difficulty' => $overrides['difficulty'] ?? 'medium',
            'language' => 'en',
            'source' => 'ai',
            'content' => 'AI generated question',
            'options' => ['A', 'B'],
            'correct_answer' => ['correct' => 'A'],
            'default_points' => 1,
            'status' => $status,
        ]);
    }
}
