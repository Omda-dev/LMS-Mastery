<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Exceptions\BankGapException;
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

class AssessmentAssemblyApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class, RolePermissionSeeder::class]);
    }

    public function test_graded_assessment_rejects_student_personalization(): void
    {
        $admin = $this->academicAdmin();
        Sanctum::actingAs($admin, ['*']);

        $payload = $this->assessmentPayload();
        $payload['personalization_enabled'] = true;

        $this->postJson('/api/assessments', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('personalization_enabled');
    }

    public function test_invalid_blueprint_is_rejected_and_cannot_be_published(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'SQL Joins']);
        $assessment = $this->assessment($admin);
        Sanctum::actingAs($admin, ['*']);

        $this->putJson("/api/assessments/{$assessment->id}/blueprint", [
            'total_marks' => 2,
            'rows' => [[
                'topic_id' => $topic->id,
                'weight_percentage' => 80,
                'easy_count' => 0,
                'medium_count' => 2,
                'hard_count' => 0,
            ]],
            'type_counts' => [['question_type' => 'single_choice', 'item_count' => 2]],
        ])->assertUnprocessable()->assertJsonValidationErrors('rows');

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
        $blueprint->rows()->create(['topic_id' => $topic->id, 'weight_percentage' => 100, 'easy_count' => 0, 'medium_count' => 2, 'hard_count' => 0]);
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
            'personalization_enabled' => false,
            'form_count' => 2,
            'randomize_item_order' => true,
            'randomize_option_order' => true,
            'duration_minutes' => 45,
            'attempt_limit' => 1,
            'result_selection_rule' => 'highest',
            'result_release_mode' => 'manual',
        ];
    }

    private function question(User $creator, Topic $topic, string $content, string $status): Question
    {
        return Question::create([
            'created_by' => $creator->id,
            'topic_id' => $topic->id,
            'type' => 'single_choice',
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
}
