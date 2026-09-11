<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\Assessment;
use App\Models\AssessmentForm;
use App\Models\AssemblyRun;
use App\Models\Question;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Phase S-1: seed is backend-owned. The normal Academic assemble request no
 * longer needs to supply `seed`; AssemblySeedResolver (a thin, additive
 * service) resolves it before calling the UNCHANGED
 * DeterministicAssemblyService::assemble() — which still only ever receives
 * a plain positive int in $options['seed'], exactly as before.
 */
class AssemblySeedResolutionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create();
        $this->admin->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);
    }

    public function test_assemble_request_without_seed_succeeds(): void
    {
        [$assessment] = $this->poolFixture();
        Sanctum::actingAs($this->admin, ['*']);

        $response = $this->postJson("/api/assessments/{$assessment->id}/assemble", [
            'audience_key' => 'no-seed-test',
            'form_count' => 1,
        ])->assertOk();

        $this->assertSame(1, $response->json('data.created'));
        $this->assertNotEmpty($response->json('data.forms.0.items') ?? $response->json('data.forms.0.item_count'));
    }

    public function test_backend_generates_and_persists_a_valid_seed_when_omitted(): void
    {
        [$assessment] = $this->poolFixture();
        Sanctum::actingAs($this->admin, ['*']);

        $this->postJson("/api/assessments/{$assessment->id}/assemble", [
            'audience_key' => 'gen-seed-test',
            'form_count' => 1,
        ])->assertOk();

        $run = AssemblyRun::query()->where('assessment_id', $assessment->id)->latest('created_at')->first();
        $this->assertNotNull($run);
        $this->assertNotNull($run->seed);
        $this->assertGreaterThan(0, (int) $run->seed);

        $form = AssessmentForm::query()->where('assessment_id', $assessment->id)->first();
        $this->assertNotNull($form->seed);
        $this->assertGreaterThan(0, (int) $form->seed);
        // Per-form seed is always baseSeed*1000+formIndex — confirm the
        // persisted base (assembly_runs.seed) is genuinely that form's base.
        $this->assertSame((int) $run->seed, intdiv((int) $form->seed, 1000));
    }

    public function test_repeated_no_seed_assembly_reuses_persisted_base_seed_and_hits_cache(): void
    {
        [$assessment] = $this->poolFixture();
        Sanctum::actingAs($this->admin, ['*']);

        $first = $this->postJson("/api/assessments/{$assessment->id}/assemble", [
            'audience_key' => 'reuse-test',
            'form_count' => 1,
        ])->assertOk();
        $firstFormId = $first->json('data.forms.0.id');
        $firstSeed = $first->json('data.forms.0.seed');
        $this->assertSame(1, $first->json('data.created'));

        $second = $this->postJson("/api/assessments/{$assessment->id}/assemble", [
            'audience_key' => 'reuse-test',
            'form_count' => 1,
        ])->assertOk();

        // Reaches DeterministicAssemblyService's own existing cache
        // short-circuit — no unnecessary new form, the same row is returned.
        $this->assertSame(0, $second->json('data.created'));
        $this->assertTrue($second->json('data.repeatable'));
        $this->assertSame($firstFormId, $second->json('data.forms.0.id'));
        $this->assertSame($firstSeed, $second->json('data.forms.0.seed'));
        $this->assertDatabaseCount('assessment_forms', 1);
    }

    public function test_different_delivery_scope_gets_its_own_generated_seed(): void
    {
        [$assessment] = $this->poolFixture();
        Sanctum::actingAs($this->admin, ['*']);

        $first = $this->postJson("/api/assessments/{$assessment->id}/assemble", [
            'audience_key' => 'scope-a',
            'form_count' => 1,
        ])->assertOk();

        $second = $this->postJson("/api/assessments/{$assessment->id}/assemble", [
            'audience_key' => 'scope-b',
            'form_count' => 1,
        ])->assertOk();

        // Two independent delivery scopes must not be forced onto the same
        // base seed just because they share an assessment.
        $this->assertNotSame($first->json('data.forms.0.seed'), $second->json('data.forms.0.seed'));
        $this->assertSame(1, $second->json('data.created'));
    }

    public function test_explicit_seed_remains_accepted_for_backward_compatibility(): void
    {
        [$assessment] = $this->poolFixture();
        Sanctum::actingAs($this->admin, ['*']);

        $response = $this->postJson("/api/assessments/{$assessment->id}/assemble", [
            'audience_key' => 'explicit-seed-test',
            'form_count' => 1,
            'seed' => 4242,
        ])->assertOk();

        $this->assertSame(4242000, $response->json('data.forms.0.seed'));
        $this->assertDatabaseHas('assembly_runs', ['assessment_id' => $assessment->id, 'seed' => 4242]);
    }

    public function test_invalid_explicit_seed_still_fails_validation(): void
    {
        [$assessment] = $this->poolFixture();
        Sanctum::actingAs($this->admin, ['*']);

        $this->postJson("/api/assessments/{$assessment->id}/assemble", [
            'audience_key' => 'bad-seed-test',
            'form_count' => 1,
            'seed' => 0,
        ])->assertUnprocessable()->assertJsonValidationErrors('seed');

        $this->postJson("/api/assessments/{$assessment->id}/assemble", [
            'audience_key' => 'bad-seed-test',
            'form_count' => 1,
            'seed' => 'not-a-number',
        ])->assertUnprocessable()->assertJsonValidationErrors('seed');

        $this->assertDatabaseCount('assessment_forms', 0);
    }

    /** @return array{0: Assessment} */
    private function poolFixture(int $need = 2): array
    {
        $assessment = Assessment::query()->create([
            'title' => 'Seed Resolution Exam',
            'type' => 'course_exam',
            'form_count' => 1,
            'randomize_item_order' => true,
            'randomize_option_order' => true,
            'duration_minutes' => 45,
            'attempt_limit' => 1,
            'result_selection_rule' => 'highest',
            'result_release_mode' => 'manual',
            'created_by' => $this->admin->id,
            'is_graded' => true,
            'status' => 'draft',
        ]);

        $topic = Topic::create(['name' => 'Seed Resolution Topic', 'kind' => 'topic', 'status' => 'active']);

        for ($i = 1; $i <= $need; $i++) {
            Question::create([
                'created_by' => $this->admin->id,
                'topic_id' => $topic->id,
                'type' => 'single_choice',
                'difficulty' => 'medium',
                'language' => 'en',
                'source' => 'human',
                'content' => "Seed resolution question {$i}",
                'options' => ['Alpha', 'Beta'],
                'correct_answer' => ['correct' => 'Beta'],
                'default_points' => 1,
                'status' => 'approved',
            ]);
        }

        $blueprint = $assessment->blueprint()->create(['total_marks' => $need]);
        $blueprint->rows()->create([
            'topic_id' => $topic->id,
            'easy_count' => 0,
            'medium_count' => $need,
            'hard_count' => 0,
        ]);
        $blueprint->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => $need]);

        return [$assessment, $topic];
    }
}
