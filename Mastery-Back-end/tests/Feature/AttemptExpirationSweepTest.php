<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\Assessment;
use App\Models\AssessmentForm;
use App\Models\Attempt;
use App\Models\AttemptAnswer;
use App\Models\Group;
use App\Models\Question;
use App\Models\Student;
use App\Models\Topic;
use App\Models\User;
use App\Services\Assessment\AttemptLifecycleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Phase T-1: `assessments:expire-attempts` finalizes an IN_PROGRESS attempt
 * whose expires_at has already passed, even when the student never sends
 * another request. It reuses AttemptLifecycleService::expireIfNeeded() (via
 * the new expireAttemptIfDue() lock wrapper) verbatim — the exact same
 * canonical finalization path request-driven expiration already uses — so
 * grading/mastery/result-release are never duplicated here.
 */
class AttemptExpirationSweepTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_expired_in_progress_attempt_is_finalized_without_student_request(): void
    {
        Carbon::setTestNow('2026-09-11 14:00:00');
        [$assessment, , $form] = $this->assembledAssessment();
        $student = $this->student();
        $attempt = $this->makeAttempt($assessment, $student, $form, [
            'started_at' => '2026-09-11 14:00:00',
            'expires_at' => '2026-09-11 14:45:00',
        ]);

        Carbon::setTestNow('2026-09-11 15:00:00'); // student never returns

        Artisan::call('assessments:expire-attempts');

        $attempt->refresh();
        $this->assertSame('auto_submitted', $attempt->state->value);
        $this->assertNotNull($attempt->submitted_at);
    }

    public function test_future_expires_at_attempt_remains_untouched(): void
    {
        Carbon::setTestNow('2026-09-11 14:00:00');
        [$assessment, , $form] = $this->assembledAssessment();
        $student = $this->student();
        $attempt = $this->makeAttempt($assessment, $student, $form, [
            'started_at' => '2026-09-11 14:00:00',
            'expires_at' => '2026-09-11 14:45:00',
        ]);

        Carbon::setTestNow('2026-09-11 14:30:00'); // still inside the window

        Artisan::call('assessments:expire-attempts');

        $attempt->refresh();
        $this->assertSame('in_progress', $attempt->state->value);
        $this->assertNull($attempt->submitted_at);
    }

    public function test_null_expires_at_attempt_remains_untouched(): void
    {
        Carbon::setTestNow('2026-09-11 14:00:00');
        [$assessment, , $form] = $this->assembledAssessment();
        $student = $this->student();
        $attempt = $this->makeAttempt($assessment, $student, $form, ['expires_at' => null]);

        Carbon::setTestNow('2026-10-01 00:00:00'); // far in the future either way

        Artisan::call('assessments:expire-attempts');

        $attempt->refresh();
        $this->assertSame('in_progress', $attempt->state->value);
    }

    public function test_already_submitted_attempt_remains_untouched(): void
    {
        Carbon::setTestNow('2026-09-11 14:00:00');
        [$assessment, , $form] = $this->assembledAssessment();
        $student = $this->student();
        $attempt = $this->makeAttempt($assessment, $student, $form, [
            'expires_at' => '2026-09-11 14:45:00',
            'state' => 'submitted',
            'submitted_at' => '2026-09-11 14:20:00',
        ]);

        Carbon::setTestNow('2026-09-11 15:00:00');

        Artisan::call('assessments:expire-attempts');

        $attempt->refresh();
        $this->assertSame('submitted', $attempt->state->value);
        $this->assertSame('2026-09-11 14:20:00', $attempt->submitted_at->format('Y-m-d H:i:s'));
    }

    public function test_running_the_command_twice_is_idempotent(): void
    {
        Carbon::setTestNow('2026-09-11 14:00:00');
        [$assessment, , $form] = $this->assembledAssessment();
        $student = $this->student();
        $attempt = $this->makeAttempt($assessment, $student, $form, [
            'expires_at' => '2026-09-11 14:45:00',
        ]);

        Carbon::setTestNow('2026-09-11 15:00:00');

        Artisan::call('assessments:expire-attempts');
        $attempt->refresh();
        $firstSubmittedAt = $attempt->submitted_at;
        $firstScore = $attempt->score;

        Artisan::call('assessments:expire-attempts');
        $attempt->refresh();

        $this->assertSame('auto_submitted', $attempt->state->value);
        $this->assertTrue($attempt->submitted_at->eq($firstSubmittedAt));
        $this->assertEquals($firstScore, $attempt->score);
        $this->assertDatabaseCount('attempts', 1);
    }

    public function test_command_driven_and_request_driven_expiration_produce_the_same_canonical_status(): void
    {
        Carbon::setTestNow('2026-09-11 14:00:00');
        [$assessment, , $form] = $this->assembledAssessment();
        $studentA = $this->student();
        [$userB, $studentB] = $this->studentWithUser();
        $attemptA = $this->makeAttempt($assessment, $studentA, $form, ['expires_at' => '2026-09-11 14:45:00']);
        $attemptB = $this->makeAttempt($assessment, $studentB, $form, ['expires_at' => '2026-09-11 14:45:00']);

        Carbon::setTestNow('2026-09-11 15:00:00');

        Artisan::call('assessments:expire-attempts');
        $attemptA->refresh();

        Sanctum::actingAs($userB, ['*']);
        $this->getJson("/api/student/attempts/{$attemptB->id}")->assertOk();
        $attemptB->refresh();

        $this->assertSame($attemptA->state->value, $attemptB->state->value);
        $this->assertTrue($attemptA->submitted_at->eq($attemptB->submitted_at));
        $this->assertSame($attemptA->result_status->value, $attemptB->result_status->value);
        $this->assertEquals($attemptA->score, $attemptB->score);
    }

    public function test_canonical_timestamps_match_existing_lifecycle_semantics(): void
    {
        Carbon::setTestNow('2026-09-11 14:00:00');
        [$assessment, , $form] = $this->assembledAssessment();
        $student = $this->student();
        $attempt = $this->makeAttempt($assessment, $student, $form, ['expires_at' => '2026-09-11 14:45:00']);

        Carbon::setTestNow('2026-09-11 15:10:00'); // sweep runs 25 minutes late

        Artisan::call('assessments:expire-attempts');
        $attempt->refresh();

        // submitted_at is the DEADLINE, not the moment the sweep happened to run.
        $this->assertSame('2026-09-11 14:45:00', $attempt->submitted_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-09-11 15:10:00', $attempt->auto_submitted_at->format('Y-m-d H:i:s'));
    }

    public function test_attempt_extending_beyond_last_allowed_start_stays_active_until_its_own_expires_at(): void
    {
        Carbon::setTestNow('2026-09-11 16:59:00');
        [$assessment, , $form] = $this->assembledAssessment([
            'last_allowed_start' => '2026-09-11 17:00:00',
        ]);
        $student = $this->student();
        // Legitimately started one minute before the window closed.
        $attempt = $this->makeAttempt($assessment, $student, $form, [
            'started_at' => '2026-09-11 16:59:00',
            'expires_at' => '2026-09-11 17:44:00', // 45-minute duration
        ]);

        Carbon::setTestNow('2026-09-11 17:30:00'); // past last_allowed_start, before expires_at
        Artisan::call('assessments:expire-attempts');
        $attempt->refresh();
        $this->assertSame('in_progress', $attempt->state->value, 'last_allowed_start must not clip an already-started attempt');

        Carbon::setTestNow('2026-09-11 17:45:00'); // now past its own expires_at
        Artisan::call('assessments:expire-attempts');
        $attempt->refresh();
        $this->assertSame('auto_submitted', $attempt->state->value);
    }

    public function test_availability_window_does_not_influence_sweep_selection(): void
    {
        Carbon::setTestNow('2026-09-11 14:00:00');
        [$assessment, , $form] = $this->assembledAssessment();
        $student = $this->student();
        $attempt = $this->makeAttempt($assessment, $student, $form, ['expires_at' => '2026-09-11 14:45:00']);

        // The assessment is now fully "closed" for new starts — irrelevant to
        // an attempt that already started.
        $assessment->update([
            'available_from' => '2026-12-01 00:00:00',
            'last_allowed_start' => '2026-01-01 00:00:00',
        ]);

        Carbon::setTestNow('2026-09-11 15:00:00');
        Artisan::call('assessments:expire-attempts');

        $attempt->refresh();
        $this->assertSame('auto_submitted', $attempt->state->value);
    }

    public function test_group_membership_does_not_influence_expiration(): void
    {
        Carbon::setTestNow('2026-09-11 14:00:00');
        [$assessment, , $form] = $this->assembledAssessment();
        $student = $this->student();
        $attempt = $this->makeAttempt($assessment, $student, $form, ['expires_at' => '2026-09-11 14:45:00']);

        // Assign a group the student is not (and was never) a member of.
        $group = Group::query()->create(['name' => 'Cohort Z', 'status' => 'active']);
        $assessment->groups()->sync([$group->id]);

        Carbon::setTestNow('2026-09-11 15:00:00');
        Artisan::call('assessments:expire-attempts');

        $attempt->refresh();
        $this->assertSame('auto_submitted', $attempt->state->value);
    }

    public function test_manual_release_mode_stays_unreleased_after_sweep(): void
    {
        Carbon::setTestNow('2026-09-11 14:00:00');
        [$assessment, , $form] = $this->assembledAssessment(['result_release_mode' => 'manual']);
        $student = $this->student();
        $attempt = $this->makeAttempt($assessment, $student, $form, ['expires_at' => '2026-09-11 14:45:00']);

        Carbon::setTestNow('2026-09-11 15:00:00');
        Artisan::call('assessments:expire-attempts');

        $attempt->refresh();
        $this->assertSame('auto_submitted', $attempt->state->value);
        $this->assertNull($attempt->released_at);
        $this->assertDatabaseMissing('assessment_result_releases', ['attempt_id' => $attempt->id, 'status' => 'released']);
    }

    public function test_immediate_release_mode_still_releases_after_sweep_exactly_like_a_manual_submit(): void
    {
        Carbon::setTestNow('2026-09-11 14:00:00');
        [$assessment, , $form] = $this->assembledAssessment(['result_release_mode' => 'immediate']);
        $student = $this->student();
        $attempt = $this->makeAttempt($assessment, $student, $form, ['expires_at' => '2026-09-11 14:45:00']);

        Carbon::setTestNow('2026-09-11 15:00:00');
        Artisan::call('assessments:expire-attempts');

        $attempt->refresh();
        $this->assertSame('auto_submitted', $attempt->state->value);
        $this->assertNotNull($attempt->released_at);
        $this->assertDatabaseHas('assessment_result_releases', ['attempt_id' => $attempt->id, 'status' => 'released', 'release_mode' => 'immediate']);
    }

    public function test_one_failing_attempt_does_not_prevent_another_expired_attempt_from_being_processed(): void
    {
        Carbon::setTestNow('2026-09-11 14:00:00');
        [$goodAssessment, , $goodForm] = $this->assembledAssessment();
        [$badAssessment, $badQuestion, $badForm] = $this->assembledAssessment();
        $goodStudent = $this->student();
        $badStudent = $this->student();

        $goodAttempt = $this->makeAttempt($goodAssessment, $goodStudent, $goodForm, ['expires_at' => '2026-09-11 14:45:00']);
        $badAttempt = $this->makeAttempt($badAssessment, $badStudent, $badForm, ['expires_at' => '2026-09-11 14:45:00']);

        // Corrupt the frozen snapshot's type so GradingService::questionType()
        // resolves to null and gradeAnswer() hits its `default: throw` branch —
        // a real, existing failure path, not a mock.
        $badFormQuestion = $badForm->formQuestions()->first();
        $badFormQuestion->update(['question_snapshot' => array_merge(
            $badFormQuestion->question_snapshot,
            ['type' => 'not_a_real_question_type']
        )]);
        AttemptAnswer::query()->create([
            'attempt_id' => $badAttempt->id,
            'assessment_form_question_id' => $badFormQuestion->id,
            'answer' => ['B'],
            'grading_status' => 'pending',
        ]);

        Carbon::setTestNow('2026-09-11 15:00:00');
        $exitCode = Artisan::call('assessments:expire-attempts');

        $goodAttempt->refresh();
        $badAttempt->refresh();

        $this->assertSame('auto_submitted', $goodAttempt->state->value, 'a failure on one attempt must not block another');
        // The bad attempt's whole transaction (state flip included) rolled
        // back with the grading exception — it stays exactly as it was,
        // eligible to be retried on the next scheduled run, never left in a
        // half-finalized state.
        $this->assertSame('in_progress', $badAttempt->state->value);
        $this->assertNotSame(0, $exitCode);
    }

    public function test_concurrent_or_repeated_expiration_of_the_same_attempt_never_double_finalizes(): void
    {
        Carbon::setTestNow('2026-09-11 14:00:00');
        [$assessment, , $form] = $this->assembledAssessment();
        $student = $this->student();
        $attempt = $this->makeAttempt($assessment, $student, $form, ['expires_at' => '2026-09-11 14:45:00']);

        Carbon::setTestNow('2026-09-11 15:00:00');

        $lifecycle = app(AttemptLifecycleService::class);
        // Simulates two overlapping sweep runs (or a sweep racing a live
        // request) resolving to sequential, lock-serialized execution.
        $first = $lifecycle->expireAttemptIfDue($attempt->id);
        $second = $lifecycle->expireAttemptIfDue($attempt->id);

        $this->assertTrue($first);
        $this->assertFalse($second, 'the second call must be a pure no-op once the row is already finalized');
        $this->assertDatabaseCount('attempts', 1);
    }

    public function test_command_output_reports_sane_counts(): void
    {
        Carbon::setTestNow('2026-09-11 14:00:00');
        [$assessment, , $form] = $this->assembledAssessment();
        $expiredStudent = $this->student();
        $futureStudent = $this->student();
        $untimedStudent = $this->student();

        $this->makeAttempt($assessment, $expiredStudent, $form, ['expires_at' => '2026-09-11 14:45:00']);
        $this->makeAttempt($assessment, $futureStudent, $form, ['expires_at' => '2026-09-11 20:00:00']);
        $this->makeAttempt($assessment, $untimedStudent, $form, ['expires_at' => null]);

        Carbon::setTestNow('2026-09-11 15:00:00');
        Artisan::call('assessments:expire-attempts');
        $output = Artisan::output();

        $this->assertStringContainsString('Examined: 1', $output);
        $this->assertStringContainsString('Expired: 1', $output);
        $this->assertStringContainsString('Skipped: 0', $output);
        $this->assertStringContainsString('Failed: 0', $output);
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function student(): Student
    {
        [, $student] = $this->studentWithUser();

        return $student;
    }

    private function studentWithUser(): array
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);
        $student = Student::query()->create([
            'user_id' => $user->id,
            'external_id' => 'SWEEP-' . $user->id,
            'full_name' => 'Sweep Student',
            'status' => 'active',
        ]);

        return [$user, $student];
    }

    private function assembledAssessment(array $overrides = []): array
    {
        $creator = User::factory()->create();
        $assessment = Assessment::query()->create([
            'created_by' => $creator->id,
            'title' => 'Sweep Exam',
            'type' => 'course_exam',
            'status' => 'published',
            'is_graded' => true,
            'attempt_limit' => 3,
            'duration_minutes' => 45,
            ...$overrides,
        ]);

        $topic = Topic::query()->create([
            'crm_external_id' => 'SWEEP-TOPIC-' . uniqid(),
            'name' => 'Sweep Topic',
            'is_active' => true,
        ]);
        $question = Question::query()->create([
            'created_by' => $creator->id,
            'topic_id' => $topic->id,
            'source' => 'human_authored',
            'status' => 'approved',
            'difficulty' => 'easy',
            'mark' => 2,
            'language' => 'en',
            'type' => 'single_choice',
            'content' => 'Sweep question',
            'options' => ['A', 'B'],
            'correct_answer' => ['B'],
        ]);
        $form = AssessmentForm::query()->create([
            'assessment_id' => $assessment->id,
            'form_index' => 1,
            'version' => '1',
            'deterministic_seed' => 'sweep-' . uniqid(),
        ]);
        $form->formQuestions()->create([
            'question_id' => $question->id,
            'position' => 1,
            'question_snapshot' => [
                'content' => 'Sweep question',
                'type' => 'single_choice',
                'options' => ['A', 'B'],
                'answer_key' => ['B'],
                'marks' => 2,
            ],
            'points' => 2,
        ]);

        return [$assessment, $question, $form];
    }

    private function makeAttempt(Assessment $assessment, Student $student, AssessmentForm $form, array $overrides = []): Attempt
    {
        return Attempt::query()->create([
            'assessment_id' => $assessment->id,
            'form_id' => $form->id,
            'assessment_form_id' => $form->id,
            'form_version' => $form->version,
            'student_id' => $student->id,
            'attempt_number' => 1,
            'state' => 'in_progress',
            'started_at' => now(),
            'expires_at' => now()->addMinutes(45),
            'last_saved_at' => now(),
            'item_order_snapshot' => [],
            ...$overrides,
        ]);
    }
}
