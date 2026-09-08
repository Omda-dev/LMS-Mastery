<?php

namespace Tests\Feature;

use App\Enums\QuestionStatus;
use App\Enums\RoleEnum;
use App\Models\Question;
use App\Models\Topic;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class QuestionGovernanceApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class, RolePermissionSeeder::class]);
    }

    public function test_instructor_can_create_all_supported_question_types(): void
    {
        [$instructor, $topic] = $this->instructorAndTopic();
        Sanctum::actingAs($instructor, ['*']);

        $answers = [
            'single_choice' => ['options' => ['A', 'B'], 'correct' => 'A'],
            'multiple_response' => ['options' => ['A', 'B'], 'correct' => ['A', 'B']],
            'true_false' => ['correct' => true],
            'short_answer' => ['model_answer' => 'Expected answer'],
            'numeric' => ['correct' => 42],
            'code' => ['starter_code' => 'function solve() {}', 'rubric' => 'Correct output and readable code.'],
        ];

        foreach ($answers as $type => $answer) {
            $this->postJson('/api/questions', $this->payload($topic, $type, $answer))
                ->assertCreated()
                ->assertJsonPath('data.type', $type)
                ->assertJsonPath('data.status', 'draft');
        }

        $this->assertSame(6, Question::query()->where('created_by', $instructor->id)->count());
    }

    public function test_required_metadata_and_type_specific_answer_are_validated(): void
    {
        [$instructor] = $this->instructorAndTopic();
        Sanctum::actingAs($instructor, ['*']);

        $this->postJson('/api/questions', [
            'text' => 'Incomplete item',
            'type' => 'single_choice',
            'source' => 'human',
            'answer' => ['options' => ['Only one'], 'correct' => 'Missing'],
        ])->assertUnprocessable()->assertJsonValidationErrors([
            'topic_id', 'difficulty', 'marks', 'language', 'answer',
        ]);
    }

    public function test_ai_source_requires_a_generation_brief_and_provenance_is_immutable(): void
    {
        [$instructor, $topic] = $this->instructorAndTopic();
        Sanctum::actingAs($instructor, ['*']);

        $payload = $this->payload($topic, 'numeric', ['correct' => 12]);
        $payload['source'] = 'ai';

        $this->postJson('/api/questions', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('generation_brief');

        $payload['generation_brief'] = 'Generate one numeric SQL aggregation question.';
        $questionId = $this->postJson('/api/questions', $payload)->assertCreated()->json('data.id');

        $update = $payload;
        $update['source'] = 'human';
        unset($update['generation_brief']);
        $this->putJson("/api/questions/{$questionId}", $update)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('source');
    }

    public function test_instructor_cannot_approve_even_their_own_question(): void
    {
        [$instructor, $topic] = $this->instructorAndTopic();
        $question = $this->question($instructor, $topic, QuestionStatus::IN_REVIEW);
        Sanctum::actingAs($instructor, ['*']);

        $this->postJson("/api/questions/{$question->id}/review", ['decision' => 'approve'])
            ->assertForbidden();
    }

    public function test_content_reviewer_can_approve_an_in_review_question(): void
    {
        [$instructor, $topic] = $this->instructorAndTopic();
        $question = $this->question($instructor, $topic, QuestionStatus::IN_REVIEW);
        $reviewer = User::factory()->create();
        $reviewer->assignRole(RoleEnum::CONTENT_REVIEWER->value);
        Sanctum::actingAs($reviewer, ['*']);

        $this->postJson("/api/questions/{$question->id}/review", ['decision' => 'approve'])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        $this->assertDatabaseHas('questions', [
            'id' => $question->id,
            'status' => 'approved',
            'reviewed_by' => $reviewer->id,
        ]);
    }

    public function test_system_administrator_cannot_approve_an_in_review_question(): void
    {
        [$instructor, $topic] = $this->instructorAndTopic();
        $question = $this->question($instructor, $topic, QuestionStatus::IN_REVIEW);
        $systemAdmin = User::factory()->create();
        $systemAdmin->assignRole(RoleEnum::SYSTEM_ADMINISTRATOR->value);
        Sanctum::actingAs($systemAdmin, ['*']);

        $this->postJson("/api/questions/{$question->id}/review", ['decision' => 'approve'])
            ->assertForbidden();
    }

    public function test_academic_administrator_can_approve_an_in_review_question(): void
    {
        [$instructor, $topic] = $this->instructorAndTopic();
        $question = $this->question($instructor, $topic, QuestionStatus::IN_REVIEW);
        $admin = User::factory()->create();
        $admin->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);
        Sanctum::actingAs($admin, ['*']);

        $this->postJson("/api/questions/{$question->id}/review", ['decision' => 'approve'])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        $this->assertDatabaseHas('questions', [
            'id' => $question->id,
            'status' => 'approved',
            'reviewed_by' => $admin->id,
        ]);
    }

    public function test_practice_and_graded_eligibility_scopes_follow_governance(): void
    {
        [$instructor, $topic] = $this->instructorAndTopic();
        $approved = $this->question($instructor, $topic, QuestionStatus::APPROVED);
        $aiDraft = $this->question($instructor, $topic, QuestionStatus::DRAFT, 'ai');
        $humanDraft = $this->question($instructor, $topic, QuestionStatus::DRAFT);
        $aiRejected = $this->question($instructor, $topic, QuestionStatus::REJECTED, 'ai');

        $owned = Question::query()->where('created_by', $instructor->id);

        $this->assertEqualsCanonicalizing([$approved->id], (clone $owned)->eligibleForGraded()->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$approved->id, $aiDraft->id], (clone $owned)->eligibleForPractice()->pluck('id')->all());
        $this->assertNotContains($humanDraft->id, (clone $owned)->eligibleForPractice()->pluck('id')->all());
        $this->assertNotContains($aiRejected->id, (clone $owned)->eligibleForPractice()->pluck('id')->all());
    }

    private function instructorAndTopic(): array
    {
        $instructor = User::factory()->create();
        $instructor->assignRole(RoleEnum::INSTRUCTOR->value);
        $topic = Topic::create(['name' => 'SQL Joins']);

        return [$instructor, $topic];
    }

    private function payload(Topic $topic, string $type, array $answer): array
    {
        return [
            'text' => "Question for {$type}",
            'type' => $type,
            'topic_id' => $topic->id,
            'difficulty' => 'medium',
            'marks' => 2,
            'language' => 'en',
            'source' => 'human',
            'explanation' => 'Optional explanation.',
            'answer' => $answer,
        ];
    }

    private function question(
        User $creator,
        Topic $topic,
        QuestionStatus $status,
        string $source = 'human'
    ): Question {
        return Question::create([
            'created_by' => $creator->id,
            'topic_id' => $topic->id,
            'type' => 'numeric',
            'difficulty' => 'easy',
            'language' => 'en',
            'source' => $source,
            'generation_brief' => $source === 'ai' ? 'Generate a numeric item.' : null,
            'content' => 'What is two plus two?',
            'correct_answer' => ['correct' => 4],
            'default_points' => 1,
            'status' => $status,
        ]);
    }
}
