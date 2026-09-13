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
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Student-assessment UX fix: the generic page-level banner
 * "The configured attempt limit has been reached." (only ever thrown by
 * AttemptLifecycleService::startOrResume() when a start is actually
 * attempted) gave students no per-assessment signal beforehand. This proves
 * the new fields on GET /api/student/assessments (and the single-assessment
 * show()) — `attempts_used`, `attempts_remaining`, `attempt_limit_reached`,
 * `has_released_result` — are derived from the exact same server data
 * AttemptLifecycleService itself enforces against, never a guess.
 */
class StudentAssessmentAttemptStateTest extends TestCase
{
    use RefreshDatabase;

    private function student(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);
        Student::query()->create([
            'user_id' => $user->id,
            'external_id' => 'ATT-STATE-'.$user->id,
            'full_name' => 'Attempt State Student',
            'status' => 'active',
        ]);

        return $user;
    }

    /** @return array{0: Assessment, 1: \App\Models\AssessmentFormQuestion} */
    private function assembledAssessment(array $overrides = []): array
    {
        $creator = User::factory()->create();
        $assessment = Assessment::query()->create(array_merge([
            'created_by' => $creator->id,
            'title' => 'Attempt State Exam',
            'type' => 'course_exam',
            'status' => 'published',
            'is_graded' => true,
            'attempt_limit' => 2,
            'duration_minutes' => 30,
        ], $overrides));

        $topic = Topic::query()->create(['name' => 'Attempt State Topic '.uniqid(), 'is_active' => true]);
        $question = Question::query()->create([
            'created_by' => $creator->id,
            'topic_id' => $topic->id,
            'source' => 'human_authored',
            'status' => 'approved',
            'difficulty' => 'easy',
            'mark' => 2,
            'language' => 'en',
            'type' => 'single_choice',
            'content' => 'Attempt state question',
            'options' => ['A', 'B'],
            'correct_answer' => ['correct' => 'A'],
        ]);
        $form = AssessmentForm::query()->create([
            'assessment_id' => $assessment->id,
            'form_index' => 1,
            'version' => '1',
            'deterministic_seed' => 'attempt-state-'.uniqid(),
        ]);
        $formQuestion = $form->formQuestions()->create([
            'question_id' => $question->id,
            'position' => 1,
            'question_snapshot' => [
                'version_at' => $question->updated_at?->toISOString(),
                'content' => $question->content,
                'type' => 'single_choice',
                'options' => ['A', 'B'],
                'answer_key' => Question::normalizeAnswerKey($question->correct_answer),
                'marks' => 2,
            ],
            'points' => 2,
        ]);

        return [$assessment, $formQuestion];
    }

    private function itemFor(array $body, string $assessmentId): array
    {
        return collect($body['data']['items'])->firstWhere('id', $assessmentId);
    }

    // ==================== A: active attempt ====================

    public function test_an_assessment_with_an_active_attempt_reports_it_and_is_not_limit_reached(): void
    {
        [$assessment] = $this->assembledAssessment(['attempt_limit' => 3]);
        $user = $this->student();
        Sanctum::actingAs($user, ['*']);

        $started = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")->assertCreated();
        $attemptId = $started->json('data.id');

        $body = $this->getJson('/api/student/assessments')->assertOk()->json();
        $item = $this->itemFor($body, $assessment->id);

        $this->assertSame($attemptId, $item['active_attempt_id']);
        $this->assertSame(1, $item['attempts_used']);
        $this->assertSame(2, $item['attempts_remaining']);
        $this->assertFalse($item['attempt_limit_reached']);
    }

    // ==================== B: attempt limit exhausted ====================

    public function test_attempts_used_and_limit_reached_are_derived_from_the_exact_same_count_the_backend_enforces(): void
    {
        [$assessment, $formQuestion] = $this->assembledAssessment(['attempt_limit' => 1]);
        $user = $this->student();
        Sanctum::actingAs($user, ['*']);

        $started = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")->assertCreated();
        $attemptId = $started->json('data.id');
        $this->postJson("/api/student/attempts/{$attemptId}/answers", [
            'assessment_form_question_id' => $formQuestion->id,
            'answer' => ['A'],
        ])->assertOk();
        $this->postJson("/api/student/attempts/{$attemptId}/submit")->assertOk();

        $body = $this->getJson('/api/student/assessments')->assertOk()->json();
        $item = $this->itemFor($body, $assessment->id);

        $this->assertNull($item['active_attempt_id']);
        $this->assertSame(1, $item['attempts_used']);
        $this->assertSame(1, $item['attempt_limit']);
        $this->assertSame(0, $item['attempts_remaining']);
        $this->assertTrue($item['attempt_limit_reached']);

        // Proves the display can never disagree with real enforcement: a
        // start attempt against this exact assessment must now be rejected
        // with the same message the old generic banner surfaced.
        $this->postJson("/api/student/assessments/{$assessment->id}/attempts")
            ->assertStatus(422)
            ->assertJsonPath('message', 'The configured attempt limit has been reached.');
    }

    public function test_has_released_result_is_true_only_after_the_attempt_is_actually_released(): void
    {
        [$assessment, $formQuestion] = $this->assembledAssessment(['attempt_limit' => 1]);
        $user = $this->student();
        Sanctum::actingAs($user, ['*']);

        $started = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")->assertCreated();
        $attemptId = $started->json('data.id');
        $this->postJson("/api/student/attempts/{$attemptId}/answers", [
            'assessment_form_question_id' => $formQuestion->id,
            'answer' => ['A'],
        ])->assertOk();
        $this->postJson("/api/student/attempts/{$attemptId}/submit")->assertOk();

        $beforeRelease = $this->itemFor($this->getJson('/api/student/assessments')->assertOk()->json(), $assessment->id);
        $this->assertTrue($beforeRelease['attempt_limit_reached']);
        $this->assertFalse($beforeRelease['has_released_result']);

        \App\Models\Attempt::query()->whereKey($attemptId)->update(['released_at' => now()]);

        $afterRelease = $this->itemFor($this->getJson('/api/student/assessments')->assertOk()->json(), $assessment->id);
        $this->assertTrue($afterRelease['has_released_result']);
    }

    // ==================== D: available, attempts remain ====================

    public function test_a_fresh_assessment_with_no_attempts_yet_reports_zero_used_and_full_remaining(): void
    {
        [$assessment] = $this->assembledAssessment(['attempt_limit' => 3]);
        $user = $this->student();
        Sanctum::actingAs($user, ['*']);

        $item = $this->itemFor($this->getJson('/api/student/assessments')->assertOk()->json(), $assessment->id);

        $this->assertNull($item['active_attempt_id']);
        $this->assertSame(0, $item['attempts_used']);
        $this->assertSame(3, $item['attempts_remaining']);
        $this->assertFalse($item['attempt_limit_reached']);
        $this->assertFalse($item['has_released_result']);
    }

    // ==================== show() parity ====================

    public function test_show_endpoint_reports_the_same_attempt_state_fields_as_the_list(): void
    {
        [$assessment] = $this->assembledAssessment(['attempt_limit' => 1]);
        $user = $this->student();
        Sanctum::actingAs($user, ['*']);

        $this->postJson("/api/student/assessments/{$assessment->id}/attempts")->assertCreated();

        $show = $this->getJson("/api/student/assessments/{$assessment->id}")->assertOk()->json('data');

        $this->assertSame(1, $show['attempts_used']);
        $this->assertSame(1, $show['attempt_limit']);
        $this->assertSame(0, $show['attempts_remaining']);
        $this->assertNotNull($show['active_attempt_id']);
    }
}
