<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\Assessment;
use App\Models\Question;
use App\Models\Topic;
use App\Models\User;
use App\Services\Assessment\DeterministicAssemblyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * FA-1: AssessmentFormResource preview is derived from the FROZEN
 * question_snapshot, exposes per-form distribution, gates answer keys on the
 * assemble ability, and never surfaces an unapproved question.
 */
class FormPreviewResourceTest extends TestCase
{
    use RefreshDatabase;

    private function academicAdmin(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);

        return $user;
    }

    private function assessment(User $creator): Assessment
    {
        return Assessment::query()->create([
            'title' => 'SQL Course Exam',
            'type' => 'course_exam',
            'form_count' => 2,
            'randomize_item_order' => true,
            'randomize_option_order' => true,
            'duration_minutes' => 45,
            'attempt_limit' => 1,
            'result_selection_rule' => 'highest',
            'result_release_mode' => 'manual',
            'created_by' => $creator->id,
            'is_graded' => true,
            'status' => 'draft',
        ]);
    }

    private function question(User $creator, Topic $topic, string $content, string $status, string $source = 'human'): Question
    {
        return Question::create([
            'created_by' => $creator->id,
            'topic_id' => $topic->id,
            'type' => 'single_choice',
            'difficulty' => 'medium',
            'language' => 'en',
            'source' => $source,
            'content' => $content,
            'options' => ['Alpha', 'Beta', 'Gamma'],
            'correct_answer' => ['correct' => 'Beta'],
            'explanation' => "Because {$content}",
            'default_points' => 1,
            'status' => $status,
        ]);
    }

    /** @return array{0: Assessment, 1: Topic, 2: User} */
    private function assembledFixture(int $need = 2, array $extra = []): array
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'SQL Joins', 'kind' => 'topic', 'status' => 'active']);
        $assessment = $this->assessment($admin);

        for ($i = 1; $i <= $need; $i++) {
            $this->question($admin, $topic, "Approved question {$i}", 'approved', $extra['source'] ?? 'human');
        }
        // Decoy that must never be assembled.
        $this->question($admin, $topic, 'Unapproved decoy', 'in_review');

        $blueprint = $assessment->blueprint()->create(['total_marks' => $need]);
        $blueprint->rows()->create(['topic_id' => $topic->id, 'easy_count' => 0, 'medium_count' => $need, 'hard_count' => 0]);
        $blueprint->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => $need]);

        app(DeterministicAssemblyService::class)->assemble($assessment, $admin, [
            'audience_key' => 'local-test', 'form_count' => 2, 'seed' => 4242,
            'randomize_item_order' => true, 'randomize_option_order' => true,
        ]);

        return [$assessment, $topic, $admin];
    }

    public function test_preview_comes_from_the_frozen_snapshot_not_the_live_question(): void
    {
        [$assessment, , $admin] = $this->assembledFixture();

        // Mutate every live question AFTER assembly.
        Question::query()->update(['content' => 'MUTATED LIVE CONTENT', 'explanation' => 'MUTATED']);

        Sanctum::actingAs($admin, ['*']);
        $items = $this->getJson("/api/assessments/{$assessment->id}/forms")
            ->assertOk()
            ->json('data.items.0.items');

        $this->assertNotEmpty($items);
        foreach ($items as $item) {
            $this->assertStringStartsWith('Approved question', $item['content']);
            $this->assertNotSame('MUTATED LIVE CONTENT', $item['content']);
            $this->assertNotSame('MUTATED', $item['explanation']);
        }
    }

    public function test_item_metadata_and_answer_key_are_returned_for_academic_admin(): void
    {
        [$assessment, $topic, $admin] = $this->assembledFixture();

        Sanctum::actingAs($admin, ['*']);
        $item = $this->getJson("/api/assessments/{$assessment->id}/forms")
            ->assertOk()
            ->json('data.items.0.items.0');

        $this->assertSame('single_choice', $item['type']);
        $this->assertSame('medium', $item['difficulty']);
        $this->assertSame($topic->id, $item['topic_id']);
        $this->assertSame('SQL Joins', $item['topic_name']);
        $this->assertSame(['Alpha', 'Beta', 'Gamma'], $item['options']);
        $this->assertSame('approved', $item['snapshot_status']);
        $this->assertSame('human', $item['source']);
        // Gated answer-key preview.
        $this->assertArrayHasKey('answer_key', $item);
        $this->assertSame(['Beta'], $item['answer_key']);
        $this->assertSame(['correct' => 'Beta', 'options' => ['Alpha', 'Beta', 'Gamma']], $item['answer']);
        $this->assertStringContainsString('Because Approved question', (string) $item['explanation']);
    }

    public function test_answer_key_is_hidden_from_a_non_assembler(): void
    {
        [$assessment] = $this->assembledFixture();

        $instructor = User::factory()->create();
        $instructor->assignRole(RoleEnum::INSTRUCTOR->value);
        Sanctum::actingAs($instructor, ['*']);

        $item = $this->getJson("/api/assessments/{$assessment->id}/forms")
            ->assertOk()
            ->json('data.items.0.items.0');

        $this->assertArrayHasKey('type', $item);
        $this->assertArrayHasKey('options', $item);
        $this->assertArrayNotHasKey('answer_key', $item);
        $this->assertArrayNotHasKey('answer', $item);
        $this->assertArrayNotHasKey('explanation', $item);
    }

    public function test_per_form_distribution_counts_are_correct(): void
    {
        [$assessment, $topic, $admin] = $this->assembledFixture(3);

        Sanctum::actingAs($admin, ['*']);
        $form = $this->getJson("/api/assessments/{$assessment->id}/forms")
            ->assertOk()
            ->json('data.items.0');

        $this->assertSame(3, $form['item_count']);
        $this->assertEquals(3.0, $form['total_marks']);
        $this->assertSame(3, $form['distribution']['types']['single_choice']);
        $this->assertSame(0, $form['distribution']['types']['true_false']);
        $this->assertSame(0, $form['distribution']['types']['code']);
        $this->assertSame(3, $form['distribution']['difficulties']['medium']);
        $this->assertSame(0, $form['distribution']['difficulties']['easy']);
        $this->assertSame([
            ['topic_id' => $topic->id, 'topic_name' => 'SQL Joins', 'count' => 3],
        ], $form['distribution']['topics']);
    }

    public function test_approved_ai_and_approved_human_questions_are_treated_identically(): void
    {
        [$assessment, , $admin] = $this->assembledFixture(2, ['source' => 'ai']);

        Sanctum::actingAs($admin, ['*']);
        $response = $this->getJson("/api/assessments/{$assessment->id}/forms")->assertOk();

        $items = $response->json('data.items.0.items');
        $this->assertCount(2, $items);
        foreach ($items as $item) {
            $this->assertSame('ai', $item['source']);
            $this->assertSame('approved', $item['snapshot_status']);
            $this->assertSame(['Beta'], $item['answer_key']);
        }
        $this->assertTrue($response->json('data.items.0.distribution.types.single_choice') === 2);
    }

    public function test_no_unapproved_question_is_present_on_any_assembled_form(): void
    {
        [$assessment, , $admin] = $this->assembledFixture();

        $decoyId = Question::query()->where('status', 'in_review')->value('id');

        Sanctum::actingAs($admin, ['*']);
        $forms = $this->getJson("/api/assessments/{$assessment->id}/forms")->assertOk()->json('data.items');

        $this->assertNotEmpty($forms);
        foreach ($forms as $form) {
            foreach ($form['items'] as $item) {
                $this->assertSame('approved', $item['snapshot_status']);
                $this->assertNotSame($decoyId, $item['question_id']);
            }
        }
    }

    public function test_enriched_resource_does_not_break_deterministic_repeatability(): void
    {
        [$assessment, , $admin] = $this->assembledFixture();

        $service = app(DeterministicAssemblyService::class);
        $second = $service->assemble($assessment->fresh(), $admin, [
            'audience_key' => 'local-test', 'form_count' => 2, 'seed' => 4242,
            'randomize_item_order' => true, 'randomize_option_order' => true,
        ]);

        $this->assertSame(0, $second['created']);
        $this->assertTrue($second['repeatable']);

        Sanctum::actingAs($admin, ['*']);
        $this->getJson("/api/assessments/{$assessment->id}/forms")
            ->assertOk()
            ->assertJsonPath('success', true);
    }
}
