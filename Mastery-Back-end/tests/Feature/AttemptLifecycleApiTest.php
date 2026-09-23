<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\Assessment;
use App\Models\AssessmentForm;
use App\Models\Question;
use App\Models\Student;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AttemptLifecycleApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_assembled_form_can_be_started_resumed_answered_and_keeps_exact_snapshot(): void
    {
        [$user] = $this->student();
        [$assessment, $question, $formQuestion] = $this->assembledAssessment();
        Sanctum::actingAs($user, ['*']);

        $first = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")
            ->assertCreated()
            ->assertJsonPath('data.items.0.content', 'Original snapshot question')
            ->assertJsonPath('data.items.0.id', $formQuestion->id)
            ->assertJsonPath('data.items.0.assessment_form_question_id', $formQuestion->id)
            ->assertJsonMissingPath('data.items.0.answer_key');

        $attemptId = $first->json('data.id');
        $expiresAt = $first->json('data.expires_at');

        $question->update(['content' => 'Edited after attempt start']);

        $this->postJson("/api/student/assessments/{$assessment->id}/attempts")
            ->assertOk()
            ->assertJsonPath('data.id', $attemptId)
            ->assertJsonPath('data.expires_at', $expiresAt)
            ->assertJsonPath('data.items.0.content', 'Original snapshot question');

        $this->postJson("/api/student/attempts/{$attemptId}/answers", [
            'assessment_form_question_id' => $formQuestion->id,
            'answer' => ['B'],
            'score' => 999,
            'expires_at' => now()->addDay()->toISOString(),
        ])
            ->assertOk()
            ->assertJsonPath('data.assessment_form_question_id', $formQuestion->id);

        $this->assertDatabaseHas('audit_events', [
            'user_id' => $user->id,
            'event_type' => 'attempt_tampering',
            'outcome' => 'ignored',
        ]);
        $this->assertDatabaseHas('attempt_answers', [
            'attempt_id' => $attemptId,
            'assessment_form_question_id' => $formQuestion->id,
        ]);

        $this->postJson("/api/student/attempts/{$attemptId}/submit")
            ->assertOk()
            ->assertJsonPath('data.state', 'submitted');
        $this->assertDatabaseHas('attempts', ['id' => $attemptId, 'score' => 2]);
        $this->assertDatabaseHas('attempt_answers', [
            'attempt_id' => $attemptId,
            'marks_awarded' => 2,
            'grading_status' => 'auto_graded',
        ]);
    }

    public function test_server_expiry_auto_submits_without_resetting_time(): void
    {
        Carbon::setTestNow('2026-08-31 10:00:00');
        [$user] = $this->student();
        [$assessment] = $this->assembledAssessment(['duration_minutes' => 1]);
        Sanctum::actingAs($user, ['*']);

        $attemptId = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")
            ->assertCreated()
            ->json('data.id');

        Carbon::setTestNow('2026-08-31 10:02:00');

        $this->getJson("/api/student/attempts/{$attemptId}")
            ->assertOk()
            ->assertJsonPath('data.state', 'auto_submitted')
            ->assertJsonPath('data.remaining_seconds', 0);

        $this->assertDatabaseHas('attempts', [
            'id' => $attemptId,
            'state' => 'auto_submitted',
        ]);
        Carbon::setTestNow();
    }

    /**
     * Group-specific exam versions redesign: a zero-assigned-group assessment
     * (this test's fixture never assigns groups) no longer round-robins
     * across multiple forms for a single student's repeat attempts — every
     * attempt now reuses the SAME single default form (the redesign's own
     * explicit "zero assigned groups -> preserve backward-compatible open
     * assessment behavior: the single default assembled form" rule). This
     * intentionally replaces the old round-robin expectation; attempt_limit
     * enforcement itself is unchanged and still covered below.
     */
    public function test_attempt_limit_is_enforced_and_zero_group_assessments_reuse_the_single_default_form(): void
    {
        [$user] = $this->student();
        [$assessment] = $this->assembledAssessment(['attempt_limit' => 2]);
        $this->addForm($assessment, 2, 'Second form question');
        Sanctum::actingAs($user, ['*']);

        $first = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")
            ->assertCreated();
        $this->postJson('/api/student/attempts/' . $first->json('data.id') . '/submit')->assertOk();

        $second = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")
            ->assertCreated();
        $this->assertSame($first->json('data.form_id'), $second->json('data.form_id'));
        $this->postJson('/api/student/attempts/' . $second->json('data.id') . '/submit')->assertOk();

        $this->postJson("/api/student/assessments/{$assessment->id}/attempts")
            ->assertStatus(422)
            ->assertJsonPath('message', 'The configured attempt limit has been reached.');
    }

    public function test_immediate_mode_releases_only_the_selected_result_to_student_results(): void
    {
        [$user] = $this->student();
        [$assessment,, $formQuestion] = $this->assembledAssessment(['result_release_mode' => 'immediate']);
        Sanctum::actingAs($user, ['*']);

        $attemptId = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")
            ->assertCreated()->json('data.id');
        $this->postJson("/api/student/attempts/{$attemptId}/answers", [
            'assessment_form_question_id' => $formQuestion->id,
            'answer' => ['B'],
        ])->assertOk();
        $this->postJson("/api/student/attempts/{$attemptId}/submit")->assertOk();

        $this->getJson('/api/student/results')
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.id', $attemptId)
            ->assertJsonPath('data.items.0.score', '2.00')
            ->assertJsonPath('data.items.0.percentage', 100)
            ->assertJsonPath('data.items.0.source', 'Auto-graded')
            ->assertJsonPath('data.items.0.questions.0.prompt', 'Original snapshot question')
            ->assertJsonPath('data.items.0.questions.0.student_answer', ['B'])
            ->assertJsonMissingPath('data.items.0.questions.0.answer_key')
            ->assertJsonMissingPath('data.items.0.questions.0.correct_answer')
            ->assertJsonMissingPath('data.items.0.questions.0.model_answer');

        [$otherUser] = $this->student();
        Sanctum::actingAs($otherUser, ['*']);
        $this->getJson('/api/student/results')
            ->assertOk()
            ->assertJsonCount(0, 'data.items');
        $this->assertDatabaseHas('assessment_result_releases', [
            'attempt_id' => $attemptId,
            'status' => 'released',
            'release_mode' => 'immediate',
        ]);
    }

    public function test_assemble_publish_then_student_can_start_and_answer_assembled_form(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);
        [$user] = $this->student();

        $topic = Topic::query()->create([
            'name' => 'SQL Joins',
            'is_active' => true,
        ]);
        $assessment = Assessment::query()->create([
            'created_by' => $admin->id,
            'title' => 'Assembled Pipeline Exam',
            'type' => 'course_exam',
            'status' => 'approved',
            'reviewed_by' => $admin->id,
            'reviewed_at' => now(),
            'is_graded' => true,
            'form_count' => 1,
            'attempt_limit' => 1,
            'duration_minutes' => 20,
            'result_release_mode' => 'immediate',
        ]);
        $blueprint = $assessment->blueprint()->create(['total_marks' => 2]);
        $blueprint->rows()->create([
            'topic_id' => $topic->id,
            'easy_count' => 0,
            'medium_count' => 2,
            'hard_count' => 0,
        ]);
        $blueprint->typeCounts()->create([
            'question_type' => 'single_choice',
            'item_count' => 2,
        ]);
        foreach (['Question A', 'Question B'] as $content) {
            Question::query()->create([
                'created_by' => $admin->id,
                'topic_id' => $topic->id,
                'source' => 'human',
                'status' => 'approved',
                'difficulty' => 'medium',
                'default_points' => 1,
                'mark' => 1,
                'language' => 'en',
                'type' => 'single_choice',
                'content' => $content,
                'options' => ['A', 'B'],
                'correct_answer' => ['correct' => 'A'],
            ]);
        }

        Sanctum::actingAs($admin, ['*']);
        $this->postJson("/api/assessments/{$assessment->id}/assemble", [
            'audience_key' => 'pipeline-test',
            'form_count' => 1,
            'seed' => 4242,
        ])->assertOk()->assertJsonPath('data.created', 1);

        $this->postJson("/api/assessments/{$assessment->id}/publish")
            ->assertOk()
            ->assertJsonPath('data.status', 'published');

        Sanctum::actingAs($user, ['*']);
        $start = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")
            ->assertCreated()
            ->assertJsonPath('data.items.0.content', fn($content) => in_array($content, ['Question A', 'Question B'], true))
            ->assertJsonMissingPath('data.items.0.answer_key');

        $itemId = $start->json('data.items.0.assessment_form_question_id')
            ?? $start->json('data.items.0.id');
        $this->assertNotEmpty($itemId);
        $this->assertSame($itemId, $start->json('data.items.0.id'));

        $this->postJson('/api/student/attempts/' . $start->json('data.id') . '/answers', [
            'assessment_form_question_id' => $itemId,
            'form_item_id' => $itemId,
            'answer' => ['A'],
        ])->assertOk();

        $this->postJson('/api/student/attempts/' . $start->json('data.id') . '/answers', [
            'assessment_form_question_id' => $start->json('data.items.1.id'),
            'answer' => ['A'],
        ])->assertOk();

        $this->postJson('/api/student/attempts/' . $start->json('data.id') . '/submit')
            ->assertOk()
            ->assertJsonPath('data.state', 'submitted');
        $this->assertDatabaseHas('attempts', [
            'id' => $start->json('data.id'),
            'score' => 2,
        ]);
    }

    /**
     * Integration-audit Step 1 regression test: True/False questions store no
     * `options` (QuestionBankQuestionMapper.php / questionForm.js both omit
     * options for this type), so the delivered snapshot never has an options
     * array either — confirming the frontend fix (ExamPlayer.jsx's dedicated
     * true_false branch) must submit the exact string tokens
     * Question::normalizeAnswerKey()/GradingService::gradeTrueFalse() already
     * expect ('true' / 'false'), not rely on an options list that never
     * arrives. This proves the backend side of that contract end to end
     * without touching Form Assembly or DeterministicAssemblyService.
     */
    public function test_true_false_question_delivers_without_options_and_grades_from_boolean_string_answer(): void
    {
        [$user] = $this->student();
        $creator = User::factory()->create();
        $assessment = Assessment::query()->create([
            'created_by' => $creator->id,
            'title' => 'True False Exam',
            'type' => 'course_exam',
            'status' => 'published',
            'is_graded' => true,
            'attempt_limit' => 1,
            'duration_minutes' => 30,
        ]);
        $topic = Topic::query()->create([
            'crm_external_id' => 'LIFE-TOPIC-TF-' . uniqid(),
            'name' => 'True False Topic',
            'is_active' => true,
        ]);
        $question = Question::query()->create([
            'created_by' => $creator->id,
            'topic_id' => $topic->id,
            'source' => 'human_authored',
            'status' => 'approved',
            'difficulty' => 'easy',
            'mark' => 3,
            'language' => 'en',
            'type' => 'true_false',
            'content' => 'PHP is a compiled language.',
            'options' => null,
            'correct_answer' => ['correct' => false],
        ]);
        $form = AssessmentForm::query()->create([
            'assessment_id' => $assessment->id,
            'form_index' => 1,
            'version' => '1',
            'deterministic_seed' => 'lifecycle-tf-1',
        ]);
        $formQuestion = $form->formQuestions()->create([
            'question_id' => $question->id,
            'position' => 1,
            'question_snapshot' => [
                'content' => $question->content,
                'type' => 'true_false',
                'options' => [],
                'answer_key' => Question::normalizeAnswerKey($question->correct_answer),
                'marks' => 3,
            ],
            'points' => 3,
        ]);

        Sanctum::actingAs($user, ['*']);

        $start = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")
            ->assertCreated()
            ->assertJsonPath('data.items.0.type', 'true_false')
            ->assertJsonPath('data.items.0.options', [])
            ->assertJsonMissingPath('data.items.0.answer_key');

        $this->postJson('/api/student/attempts/' . $start->json('data.id') . '/answers', [
            'assessment_form_question_id' => $formQuestion->id,
            'answer' => ['false'],
        ])->assertOk();

        $this->postJson('/api/student/attempts/' . $start->json('data.id') . '/submit')
            ->assertOk()
            ->assertJsonPath('data.state', 'submitted');

        $this->assertDatabaseHas('attempts', [
            'id' => $start->json('data.id'),
            'score' => 3,
        ]);
        $this->assertDatabaseHas('attempt_answers', [
            'attempt_id' => $start->json('data.id'),
            'marks_awarded' => 3,
            'grading_status' => 'auto_graded',
        ]);
    }

    private function student(): array
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);
        $student = Student::query()->create([
            'user_id' => $user->id,
            'external_id' => 'LIFECYCLE-' . $user->id,
            'full_name' => 'Lifecycle Student',
            'status' => 'active',
        ]);

        return [$user, $student];
    }

    private function assembledAssessment(array $overrides = []): array
    {
        $creator = User::factory()->create();
        $assessment = Assessment::query()->create([
            'created_by' => $creator->id,
            'title' => 'Lifecycle Exam',
            'type' => 'course_exam',
            'status' => 'published',
            'is_graded' => true,
            'attempt_limit' => 1,
            'duration_minutes' => 30,
            ...$overrides,
        ]);
        [$question, $formQuestion] = $this->addForm($assessment, 1, 'Original snapshot question');

        return [$assessment, $question, $formQuestion];
    }

    private function addForm(Assessment $assessment, int $index, string $content): array
    {
        $topic = Topic::query()->create([
            'crm_external_id' => 'LIFE-TOPIC-' . uniqid(),
            'name' => 'Lifecycle Topic ' . $index,
            'is_active' => true,
        ]);
        $question = Question::query()->create([
            'created_by' => $assessment->created_by,
            'topic_id' => $topic->id,
            'source' => 'human_authored',
            'status' => 'approved',
            'difficulty' => 'easy',
            'mark' => 2,
            'language' => 'en',
            'type' => 'single_choice',
            'content' => $content,
            'options' => ['A', 'B'],
            'correct_answer' => ['B'],
        ]);
        $form = AssessmentForm::query()->create([
            'assessment_id' => $assessment->id,
            'form_index' => $index,
            'version' => (string) $index,
            'deterministic_seed' => 'lifecycle-' . $index,
        ]);
        $formQuestion = $form->formQuestions()->create([
            'question_id' => $question->id,
            'position' => 1,
            'question_snapshot' => [
                'content' => $content,
                'type' => 'single_choice',
                'options' => ['A', 'B'],
                'answer_key' => ['B'],
                'marks' => 2,
            ],
            'points' => 2,
        ]);

        return [$question, $formQuestion];
    }
}
