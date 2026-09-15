<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\Assessment;
use App\Models\AssessmentForm;
use App\Models\AuditEvent;
use App\Models\Question;
use App\Models\Student;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Student Exam/Quiz Anti-Cheating Lock Mode V1 — server-side violation
 * recording (POST /api/student/attempts/{attempt}/violations). Reuses the
 * exact ownership-check convention (abort_unless(student_id === owner, 403))
 * and the existing AuditService::record()/audit_events table already
 * exercised by AttemptLifecycleApiTest's attempt_tampering assertion — no
 * new table, no new column.
 */
class AttemptViolationApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_record_a_violation_on_an_in_progress_attempt_and_it_is_stored_in_audit_events(): void
    {
        [$user] = $this->student();
        [$assessment] = $this->assembledAssessment();
        Sanctum::actingAs($user, ['*']);

        $attemptId = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")
            ->assertCreated()->json('data.id');

        $response = $this->postJson("/api/student/attempts/{$attemptId}/violations", ['type' => 'tab_hidden'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.type', 'tab_hidden')
            ->assertJsonPath('data.violation_count', 1)
            ->assertJsonPath('data.max_violations', 3)
            ->assertJsonPath('data.should_auto_submit', false);

        $event = AuditEvent::query()->where('event_type', 'exam_violation')->firstOrFail();
        $this->assertSame($user->id, $event->user_id);
        $this->assertSame('attempt.violation.tab_hidden', $event->action);
        $this->assertSame('recorded', $event->outcome);
        $this->assertSame($attemptId, $event->metadata['attempt_id']);
        $this->assertSame('tab_hidden', $event->metadata['type']);
        // occurred_at is server-set (AuditService::record() calls now()
        // itself) — the client never sent a timestamp in this request at
        // all; it must simply be close to the current server time.
        $this->assertLessThanOrEqual(5, abs(now()->diffInSeconds($event->occurred_at)));
    }

    public function test_client_supplied_type_outside_the_allowed_list_is_rejected(): void
    {
        [$user] = $this->student();
        [$assessment] = $this->assembledAssessment();
        Sanctum::actingAs($user, ['*']);

        $attemptId = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")
            ->assertCreated()->json('data.id');

        $this->postJson("/api/student/attempts/{$attemptId}/violations", ['type' => 'right_click'])
            ->assertStatus(422);
    }

    public function test_wrong_student_gets_403_when_recording_a_violation(): void
    {
        [$owner] = $this->student();
        [$other] = $this->student();
        [$assessment] = $this->assembledAssessment();

        Sanctum::actingAs($owner, ['*']);
        $attemptId = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")
            ->assertCreated()->json('data.id');

        Sanctum::actingAs($other, ['*']);
        $this->postJson("/api/student/attempts/{$attemptId}/violations", ['type' => 'tab_hidden'])
            ->assertStatus(403);

        // The pre-existing AuditDeniedAuthorization middleware logs every
        // 403 as its own 'authorization_denied' event regardless of this
        // feature — the assertion that matters here is that no
        // 'exam_violation' was recorded for the rejected attempt.
        $this->assertSame(0, AuditEvent::query()->where('event_type', 'exam_violation')->count());
    }

    public function test_submitted_attempt_returns_422_and_records_no_violation(): void
    {
        [$user] = $this->student();
        [$assessment] = $this->assembledAssessment();
        Sanctum::actingAs($user, ['*']);

        $attemptId = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")
            ->assertCreated()->json('data.id');
        $this->postJson("/api/student/attempts/{$attemptId}/submit")->assertOk();

        $this->postJson("/api/student/attempts/{$attemptId}/violations", ['type' => 'tab_hidden'])
            ->assertStatus(422);

        $this->assertDatabaseCount('audit_events', 0);
    }

    public function test_expired_attempt_cannot_record_a_violation(): void
    {
        Carbon::setTestNow('2026-09-15 09:00:00');
        [$user] = $this->student();
        [$assessment] = $this->assembledAssessment(['duration_minutes' => 1]);
        Sanctum::actingAs($user, ['*']);

        $attemptId = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")
            ->assertCreated()->json('data.id');

        Carbon::setTestNow('2026-09-15 09:05:00');

        $this->postJson("/api/student/attempts/{$attemptId}/violations", ['type' => 'tab_hidden'])
            ->assertStatus(422);

        $this->assertDatabaseHas('attempts', ['id' => $attemptId, 'state' => 'auto_submitted']);
        $this->assertDatabaseCount('audit_events', 0);
        Carbon::setTestNow();
    }

    public function test_violation_count_increments_server_side_and_the_third_triggers_auto_submit(): void
    {
        [$user] = $this->student();
        [$assessment] = $this->assembledAssessment();
        Sanctum::actingAs($user, ['*']);

        $attemptId = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")
            ->assertCreated()->json('data.id');

        $this->postJson("/api/student/attempts/{$attemptId}/violations", ['type' => 'tab_hidden'])
            ->assertOk()
            ->assertJsonPath('data.violation_count', 1)
            ->assertJsonPath('data.should_auto_submit', false);

        $this->postJson("/api/student/attempts/{$attemptId}/violations", ['type' => 'fullscreen_exit'])
            ->assertOk()
            ->assertJsonPath('data.violation_count', 2)
            ->assertJsonPath('data.should_auto_submit', false);

        $this->postJson("/api/student/attempts/{$attemptId}/violations", ['type' => 'window_blur'])
            ->assertOk()
            ->assertJsonPath('data.violation_count', 3)
            ->assertJsonPath('data.should_auto_submit', true);

        $this->assertDatabaseCount('audit_events', 3);
    }

    public function test_unrelated_audit_events_are_never_counted_toward_this_attempts_violations(): void
    {
        [$user] = $this->student();
        [$assessment] = $this->assembledAssessment();
        Sanctum::actingAs($user, ['*']);

        $attemptId = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")
            ->assertCreated()->json('data.id');

        // A different attempt's violation must never bleed into this count.
        [$otherUser] = $this->student();
        [$otherAssessment] = $this->assembledAssessment();
        Sanctum::actingAs($otherUser, ['*']);
        $otherAttemptId = $this->postJson("/api/student/assessments/{$otherAssessment->id}/attempts")
            ->assertCreated()->json('data.id');
        $this->postJson("/api/student/attempts/{$otherAttemptId}/violations", ['type' => 'tab_hidden'])->assertOk();

        // A non-exam_violation audit event referencing the SAME attempt id
        // (e.g. the pre-existing attempt_tampering event type) must not count.
        AuditEvent::query()->create([
            'user_id' => $user->id,
            'event_type' => 'attempt_tampering',
            'action' => 'attempt.answer.authoritative_fields',
            'outcome' => 'ignored',
            'metadata' => ['attempt_id' => $attemptId, 'type' => 'tab_hidden'],
            'occurred_at' => now(),
        ]);

        Sanctum::actingAs($user, ['*']);
        $this->postJson("/api/student/attempts/{$attemptId}/violations", ['type' => 'tab_hidden'])
            ->assertOk()
            ->assertJsonPath('data.violation_count', 1);
    }

    public function test_attempt_show_reports_the_same_server_derived_violation_count_and_it_survives_across_requests(): void
    {
        [$user] = $this->student();
        [$assessment] = $this->assembledAssessment();
        Sanctum::actingAs($user, ['*']);

        $attemptId = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")
            ->assertCreated()
            ->assertJsonPath('data.exam_violation_count', 0)
            ->json('data.id');

        $this->postJson("/api/student/attempts/{$attemptId}/violations", ['type' => 'tab_hidden'])->assertOk();
        $this->postJson("/api/student/attempts/{$attemptId}/violations", ['type' => 'fullscreen_exit'])->assertOk();

        // Simulates a browser refresh: a fresh GET, no client-held state at
        // all, must still report exactly 2 — never reset to 0.
        $this->getJson("/api/student/attempts/{$attemptId}")
            ->assertOk()
            ->assertJsonPath('data.exam_violation_count', 2);

        $this->getJson("/api/student/attempts/{$attemptId}")
            ->assertOk()
            ->assertJsonPath('data.exam_violation_count', 2);
    }

    public function test_submitted_attempts_report_a_null_violation_count_not_a_stale_number(): void
    {
        [$user] = $this->student();
        [$assessment] = $this->assembledAssessment();
        Sanctum::actingAs($user, ['*']);

        $attemptId = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")
            ->assertCreated()->json('data.id');
        $this->postJson("/api/student/attempts/{$attemptId}/violations", ['type' => 'tab_hidden'])->assertOk();
        $this->postJson("/api/student/attempts/{$attemptId}/submit")->assertOk();

        $this->getJson("/api/student/attempts/{$attemptId}")
            ->assertOk()
            ->assertJsonPath('data.state', 'submitted')
            ->assertJsonPath('data.exam_violation_count', null);
    }

    private function student(): array
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);
        $student = Student::query()->create([
            'user_id' => $user->id,
            'external_id' => 'VIOLATION-' . $user->id,
            'full_name' => 'Violation Student',
            'status' => 'active',
        ]);

        return [$user, $student];
    }

    private function assembledAssessment(array $overrides = []): array
    {
        $creator = User::factory()->create();
        $assessment = Assessment::query()->create([
            'created_by' => $creator->id,
            'title' => 'Lock Mode Exam',
            'type' => 'course_exam',
            'status' => 'published',
            'is_graded' => true,
            'attempt_limit' => 1,
            'duration_minutes' => 30,
            ...$overrides,
        ]);

        $topic = Topic::query()->create([
            'crm_external_id' => 'VIOLATION-TOPIC-' . uniqid(),
            'name' => 'Violation Topic',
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
            'content' => 'Violation fixture question',
            'options' => ['A', 'B'],
            'correct_answer' => ['B'],
        ]);
        $form = AssessmentForm::query()->create([
            'assessment_id' => $assessment->id,
            'form_index' => 1,
            'version' => '1',
            'deterministic_seed' => 'violation-1-' . uniqid(),
        ]);
        $form->formQuestions()->create([
            'question_id' => $question->id,
            'position' => 1,
            'question_snapshot' => [
                'content' => $question->content,
                'type' => 'single_choice',
                'options' => ['A', 'B'],
                'answer_key' => ['B'],
                'marks' => 2,
            ],
            'points' => 2,
        ]);

        return [$assessment, $question];
    }
}
