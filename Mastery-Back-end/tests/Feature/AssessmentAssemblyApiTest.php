<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Exceptions\BankGapException;
use App\Models\AssemblyRun;
use App\Models\Assessment;
use App\Models\AssessmentForm;
use App\Models\Attempt;
use App\Models\Group;
use App\Models\Question;
use App\Models\Student;
use App\Models\Topic;
use App\Models\User;
use App\Services\Assessment\BlueprintInspector;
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
     *
     * Group-specific exam versions redesign: form_count is now always
     * server-derived from assigned group count
     * (AssessmentAssemblyController::assemble()), so this test assigns a
     * SECOND group between the two assemble() calls to make the server
     * derive form_count=2 the second time — reproducing the exact same
     * "existing 1 form can't satisfy the new required count, but an attempt
     * already locks it" scenario the old form_count=2 request body used to
     * trigger directly.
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

        $groupA = \App\Models\Group::create(['name' => 'Group A', 'status' => 'active']);
        $groupB = \App\Models\Group::create(['name' => 'Group B', 'status' => 'active']);
        $assessment->groups()->sync([$groupA->id]);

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

        // A second group is now assigned — the server will derive
        // form_count=2 on the next assemble() call, regardless of what the
        // request body says.
        $assessment->groups()->sync([$groupA->id, $groupB->id]);

        Sanctum::actingAs($admin, ['*']);
        // Same explicit seed (always honoured — AssemblySeedResolver) so the
        // locked form (seed 555000) falls inside this request's own lookup
        // range; the server-derived form_count=2 (2 assigned groups) instead
        // of the existing 1 means the existing set can neither be reused as-is
        // nor regenerated.
        $this->postJson("/api/assessments/{$assessment->id}/assemble", [
            'audience_key' => 'local-test', 'seed' => 555,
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

    // ==================== Form Assembly search-hang fix ====================

    /**
     * Regression test built from the exact pathological SHAPE that hung the
     * server in production (one topic, 15 slots across three difficulties,
     * a scarce type locked to a single difficulty, and a large
     * interchangeable pool at another) — not the live assessment's id. The
     * assignment IS feasible; this proves the fixed search (MRV + forward-
     * checking + budget) still finds it, quickly, rather than merely timing
     * out "safely" — every constraint must hold on the result.
     */
    public function test_assembly_succeeds_quickly_for_a_feasible_but_tightly_constrained_blueprint(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'Generative AI Overview']);

        // easy: a large, mostly-interchangeable single_choice pool, plus
        // exactly as many multiple_response candidates as the type quota
        // needs and no other difficulty they could come from.
        for ($i = 0; $i < 18; $i++) {
            $this->approvedQuestion($admin, $topic, 'easy', 'single_choice');
        }
        for ($i = 0; $i < 3; $i++) {
            $this->approvedQuestion($admin, $topic, 'easy', 'true_false');
        }
        for ($i = 0; $i < 2; $i++) {
            $this->approvedQuestion($admin, $topic, 'easy', 'multiple_response');
        }
        $this->approvedQuestion($admin, $topic, 'easy', 'short_answer');
        $this->approvedQuestion($admin, $topic, 'easy', 'open_response');

        for ($i = 0; $i < 4; $i++) {
            $this->approvedQuestion($admin, $topic, 'medium', 'short_answer');
        }
        for ($i = 0; $i < 2; $i++) {
            $this->approvedQuestion($admin, $topic, 'medium', 'true_false');
        }
        for ($i = 0; $i < 2; $i++) {
            $this->approvedQuestion($admin, $topic, 'medium', 'open_response');
        }
        for ($i = 0; $i < 2; $i++) {
            $this->approvedQuestion($admin, $topic, 'medium', 'code');
        }
        $this->approvedQuestion($admin, $topic, 'medium', 'single_choice');

        // hard: numeric only available here — exactly the scarce,
        // difficulty-locked requirement that must be resolved before the
        // oversized easy pool explodes the search.
        for ($i = 0; $i < 5; $i++) {
            $this->approvedQuestion($admin, $topic, 'hard', 'numeric');
        }
        for ($i = 0; $i < 2; $i++) {
            $this->approvedQuestion($admin, $topic, 'hard', 'code');
        }
        $this->approvedQuestion($admin, $topic, 'hard', 'single_choice');
        $this->approvedQuestion($admin, $topic, 'hard', 'short_answer');
        $this->approvedQuestion($admin, $topic, 'hard', 'open_response');

        $assessment = $this->assessment($admin);
        $blueprint = $assessment->blueprint()->create([
            'total_marks' => 50,
            'easy_mark_allocations' => [1, 1, 1, 1, 1],
            'medium_mark_allocations' => [4, 4, 4, 3, 3],
            'hard_mark_allocations' => [6, 6, 5, 5, 5],
        ]);
        $blueprint->rows()->create(['topic_id' => $topic->id, 'easy_count' => 5, 'medium_count' => 5, 'hard_count' => 5]);
        foreach ([
            'single_choice' => 3, 'multiple_response' => 2, 'true_false' => 2,
            'short_answer' => 2, 'open_response' => 2, 'numeric' => 2, 'code' => 2,
        ] as $type => $count) {
            $blueprint->typeCounts()->create(['question_type' => $type, 'item_count' => $count]);
        }

        $service = app(DeterministicAssemblyService::class);
        $start = microtime(true);
        $result = $service->assemble($assessment, $admin, [
            'audience_key' => 'local-test', 'form_count' => 1, 'seed' => 777001,
            'randomize_item_order' => true, 'randomize_option_order' => true,
        ]);
        $elapsed = microtime(true) - $start;

        $this->assertLessThan(5.0, $elapsed, 'Assembly must complete in practical time for a genuinely feasible blueprint.');
        $this->assertSame(1, $result['created']);

        $items = $result['forms']->first()->formQuestions;

        $this->assertCount(15, $items, 'Exact total item count.');
        $this->assertEquals(50.0, (float) $items->sum('points'), 'Exact total marks preserved.');
        $this->assertSame(15, $items->pluck('question_id')->unique()->count(), 'No duplicate question ids within the form.');

        $byDifficulty = $items->groupBy(fn ($item) => $item->question_snapshot['difficulty']);
        $this->assertCount(5, $byDifficulty['easy'] ?? [], 'Correct easy difficulty quota.');
        $this->assertCount(5, $byDifficulty['medium'] ?? [], 'Correct medium difficulty quota.');
        $this->assertCount(5, $byDifficulty['hard'] ?? [], 'Correct hard difficulty quota.');

        $byType = $items->groupBy(fn ($item) => $item->question_snapshot['type']);
        $this->assertCount(3, $byType['single_choice'] ?? [], 'Correct single_choice type quota.');
        $this->assertCount(2, $byType['multiple_response'] ?? [], 'Correct multiple_response type quota.');
        $this->assertCount(2, $byType['true_false'] ?? [], 'Correct true_false type quota.');
        $this->assertCount(2, $byType['short_answer'] ?? [], 'Correct short_answer type quota.');
        $this->assertCount(2, $byType['open_response'] ?? [], 'Correct open_response type quota.');
        $this->assertCount(2, $byType['numeric'] ?? [], 'Correct numeric type quota.');
        $this->assertCount(2, $byType['code'] ?? [], 'Correct code type quota.');
    }

    /**
     * Search-budget guard: rather than constructing a genuinely huge search
     * (which would make this test itself slow), this injects an
     * artificially tiny node budget via the constructor override the fix
     * added — the smallest clean way to exercise the guard deterministically
     * and instantly. Any multi-slot blueprint exceeds a budget of 3 almost
     * immediately, regardless of whether it is actually solvable.
     */
    public function test_assembly_aborts_cleanly_through_bank_gap_exception_when_the_search_budget_is_exhausted(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'Generative AI Overview']);
        for ($i = 0; $i < 18; $i++) {
            $this->approvedQuestion($admin, $topic, 'easy', 'single_choice');
        }
        for ($i = 0; $i < 2; $i++) {
            $this->approvedQuestion($admin, $topic, 'easy', 'multiple_response');
        }
        for ($i = 0; $i < 5; $i++) {
            $this->approvedQuestion($admin, $topic, 'hard', 'numeric');
        }

        $assessment = $this->assessment($admin);
        $blueprint = $assessment->blueprint()->create(['total_marks' => 7]);
        $blueprint->rows()->create(['topic_id' => $topic->id, 'easy_count' => 5, 'medium_count' => 0, 'hard_count' => 2]);
        $blueprint->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => 3]);
        $blueprint->typeCounts()->create(['question_type' => 'multiple_response', 'item_count' => 2]);
        $blueprint->typeCounts()->create(['question_type' => 'numeric', 'item_count' => 2]);

        $service = new DeterministicAssemblyService(app(BlueprintInspector::class), maxSearchNodes: 3);

        try {
            $service->assemble($assessment, $admin, [
                'audience_key' => 'local-test', 'form_count' => 1, 'seed' => 555002,
            ]);
            $this->fail('Expected the search budget guard to abort assembly.');
        } catch (BankGapException $exception) {
            $this->assertSame('search_budget_exhausted', $exception->details['reason']);
            $this->assertArrayHasKey('nodes_explored', $exception->details);
            $this->assertSame(3, $exception->details['budget']);
        }

        // Controlled failure, not a hang: no partial form persisted, and the
        // assembly_run this same call created must be "failed", never left
        // "running" — both already handled by assemble()'s existing
        // catch (BankGapException) block, unchanged by this fix.
        $this->assertSame(0, AssessmentForm::where('assessment_id', $assessment->id)->count(), 'No partial form must persist.');
        $run = AssemblyRun::where('assessment_id', $assessment->id)->latest('created_at')->first();
        $this->assertNotNull($run);
        $this->assertSame('failed', $run->status, 'assembly_run must not be left running.');
    }

    private function approvedQuestion(User $creator, Topic $topic, string $difficulty, string $type): Question
    {
        $answer = match ($type) {
            'single_choice' => ['correct' => 'A'],
            'multiple_response' => ['correct' => ['A', 'B']],
            'true_false' => ['correct' => true],
            'numeric' => ['correct' => 1],
            'code' => ['starter_code' => '', 'rubric' => 'Grade for correctness.'],
            default => ['model_answer' => 'Expected answer.'],
        };
        $options = in_array($type, ['single_choice', 'multiple_response'], true) ? ['A', 'B', 'C'] : null;

        return Question::create([
            'created_by' => $creator->id,
            'topic_id' => $topic->id,
            'type' => $type,
            'difficulty' => $difficulty,
            'language' => 'en',
            'source' => 'human',
            'content' => "Question {$type} {$difficulty} ".uniqid(),
            'options' => $options,
            'correct_answer' => $answer,
            'default_points' => 1,
            'status' => 'approved',
        ]);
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

    public function test_assembly_excludes_questions_used_in_previous_assessment_for_same_group(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'Algorithms']);
        $this->question($admin, $topic, 'Q1', 'approved');
        $this->question($admin, $topic, 'Q2', 'approved');
        $this->question($admin, $topic, 'Q3', 'approved');
        $this->question($admin, $topic, 'Q4', 'approved');

        $groupA = Group::create(['name' => 'Group A', 'status' => 'active']);

        // Assessment 1 for Group A (requires 2 questions)
        $assessment1 = $this->assessment($admin);
        $blueprint1 = $assessment1->blueprint()->create(['total_marks' => 2]);
        $blueprint1->rows()->create(['topic_id' => $topic->id, 'easy_count' => 0, 'medium_count' => 2, 'hard_count' => 0]);
        $blueprint1->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => 2]);
        $assessment1->groups()->sync([$groupA->id]);

        $service = app(DeterministicAssemblyService::class);
        $res1 = $service->assemble($assessment1, $admin, [
            'audience_key' => 'local-scope', 'form_count' => 1, 'seed' => 100,
        ]);
        $usedIn1 = $res1['forms']->first()->formQuestions->pluck('question_id')->all();
        $this->assertCount(2, $usedIn1);

        // Assessment 2 for Group A (requires 2 questions)
        $assessment2 = $this->assessment($admin);
        $blueprint2 = $assessment2->blueprint()->create(['total_marks' => 2]);
        $blueprint2->rows()->create(['topic_id' => $topic->id, 'easy_count' => 0, 'medium_count' => 2, 'hard_count' => 0]);
        $blueprint2->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => 2]);
        $assessment2->groups()->sync([$groupA->id]);

        $res2 = $service->assemble($assessment2, $admin, [
            'audience_key' => 'local-scope', 'form_count' => 1, 'seed' => 100,
        ]);
        $usedIn2 = $res2['forms']->first()->formQuestions->pluck('question_id')->all();
        $this->assertCount(2, $usedIn2);

        // All questions in Assessment 2 must be strictly distinct from Assessment 1
        $this->assertEmpty(array_intersect($usedIn1, $usedIn2));
    }

    public function test_assembly_allows_questions_used_in_previous_assessment_for_different_group(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'Data Structures']);
        $this->question($admin, $topic, 'Q1', 'approved');
        $this->question($admin, $topic, 'Q2', 'approved');

        $groupA = Group::create(['name' => 'Group A', 'status' => 'active']);
        $groupB = Group::create(['name' => 'Group B', 'status' => 'active']);

        // Assessment 1 for Group A (uses the only 2 available questions)
        $assessment1 = $this->assessment($admin);
        $blueprint1 = $assessment1->blueprint()->create(['total_marks' => 2]);
        $blueprint1->rows()->create(['topic_id' => $topic->id, 'easy_count' => 0, 'medium_count' => 2, 'hard_count' => 0]);
        $blueprint1->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => 2]);
        $assessment1->groups()->sync([$groupA->id]);

        $service = app(DeterministicAssemblyService::class);
        $res1 = $service->assemble($assessment1, $admin, [
            'audience_key' => 'local-scope', 'form_count' => 1, 'seed' => 200,
        ]);
        $usedIn1 = $res1['forms']->first()->formQuestions->pluck('question_id')->all();
        $this->assertCount(2, $usedIn1);

        // Assessment 2 for Group B (requires 2 questions)
        $assessment2 = $this->assessment($admin);
        $blueprint2 = $assessment2->blueprint()->create(['total_marks' => 2]);
        $blueprint2->rows()->create(['topic_id' => $topic->id, 'easy_count' => 0, 'medium_count' => 2, 'hard_count' => 0]);
        $blueprint2->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => 2]);
        $assessment2->groups()->sync([$groupB->id]);

        // Must succeed using Q1 and Q2 because Group B has never used them
        $res2 = $service->assemble($assessment2, $admin, [
            'audience_key' => 'local-scope', 'form_count' => 1, 'seed' => 200,
        ]);
        $usedIn2 = $res2['forms']->first()->formQuestions->pluck('question_id')->all();
        $this->assertCount(2, $usedIn2);
        $this->assertEqualsCanonicalizing($usedIn1, $usedIn2);
    }

    public function test_reassembling_current_assessment_does_not_exclude_its_own_existing_questions(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'Networks']);
        $this->question($admin, $topic, 'Q1', 'approved');
        $this->question($admin, $topic, 'Q2', 'approved');

        $groupA = Group::create(['name' => 'Group A', 'status' => 'active']);

        // Assessment 1 for Group A (only 2 questions exist)
        $assessment1 = $this->assessment($admin);
        $blueprint1 = $assessment1->blueprint()->create(['total_marks' => 2]);
        $blueprint1->rows()->create(['topic_id' => $topic->id, 'easy_count' => 0, 'medium_count' => 2, 'hard_count' => 0]);
        $blueprint1->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => 2]);
        $assessment1->groups()->sync([$groupA->id]);

        $service = app(DeterministicAssemblyService::class);
        $res1 = $service->assemble($assessment1, $admin, [
            'audience_key' => 'local-scope', 'form_count' => 1, 'seed' => 300,
        ]);
        $this->assertCount(1, $res1['forms']);

        // Re-assemble the same assessment with a different seed (triggers re-generation)
        $res2 = $service->assemble($assessment1, $admin, [
            'audience_key' => 'local-scope', 'form_count' => 1, 'seed' => 301,
        ]);
        $this->assertCount(1, $res2['forms']);
        $this->assertCount(2, $res2['forms']->first()->formQuestions);
    }

    public function test_assembly_for_ungrouped_assessment_keeps_existing_behavior_with_no_exclusion(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'Databases']);
        $this->question($admin, $topic, 'Q1', 'approved');
        $this->question($admin, $topic, 'Q2', 'approved');

        // Two ungrouped assessments (zero groups assigned)
        $assessment1 = $this->assessment($admin);
        $blueprint1 = $assessment1->blueprint()->create(['total_marks' => 2]);
        $blueprint1->rows()->create(['topic_id' => $topic->id, 'easy_count' => 0, 'medium_count' => 2, 'hard_count' => 0]);
        $blueprint1->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => 2]);

        $assessment2 = $this->assessment($admin);
        $blueprint2 = $assessment2->blueprint()->create(['total_marks' => 2]);
        $blueprint2->rows()->create(['topic_id' => $topic->id, 'easy_count' => 0, 'medium_count' => 2, 'hard_count' => 0]);
        $blueprint2->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => 2]);

        $service = app(DeterministicAssemblyService::class);
        $res1 = $service->assemble($assessment1, $admin, [
            'audience_key' => 'local-scope', 'form_count' => 1, 'seed' => 400,
        ]);
        $this->assertCount(1, $res1['forms']);

        $res2 = $service->assemble($assessment2, $admin, [
            'audience_key' => 'local-scope', 'form_count' => 1, 'seed' => 400,
        ]);
        $this->assertCount(1, $res2['forms']);
        $this->assertCount(2, $res2['forms']->first()->formQuestions);
    }

    public function test_assembly_reports_bank_gap_when_all_eligible_questions_for_group_were_previously_used(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'Operating Systems']);
        $this->question($admin, $topic, 'Q1', 'approved');
        $this->question($admin, $topic, 'Q2', 'approved');

        $groupA = Group::create(['name' => 'Group A', 'status' => 'active']);

        // Assessment 1 uses the only 2 questions in the bank
        $assessment1 = $this->assessment($admin);
        $blueprint1 = $assessment1->blueprint()->create(['total_marks' => 2]);
        $blueprint1->rows()->create(['topic_id' => $topic->id, 'easy_count' => 0, 'medium_count' => 2, 'hard_count' => 0]);
        $blueprint1->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => 2]);
        $assessment1->groups()->sync([$groupA->id]);

        $service = app(DeterministicAssemblyService::class);
        $service->assemble($assessment1, $admin, [
            'audience_key' => 'local-scope', 'form_count' => 1, 'seed' => 500,
        ]);

        // Assessment 2 for Group A also needs 2 questions, but none are left for Group A
        $assessment2 = $this->assessment($admin);
        $blueprint2 = $assessment2->blueprint()->create(['total_marks' => 2]);
        $blueprint2->rows()->create(['topic_id' => $topic->id, 'easy_count' => 0, 'medium_count' => 2, 'hard_count' => 0]);
        $blueprint2->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => 2]);
        $assessment2->groups()->sync([$groupA->id]);

        Sanctum::actingAs($admin, ['*']);
        $this->postJson("/api/assessments/{$assessment2->id}/assemble", [
            'audience_key' => 'local-scope',
        ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'bank_gap');
    }
}
