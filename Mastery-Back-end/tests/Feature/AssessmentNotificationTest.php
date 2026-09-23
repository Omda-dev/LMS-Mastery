<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\Assessment;
use App\Models\AssessmentForm;
use App\Models\Attempt;
use App\Models\Course;
use App\Models\CrmGroup;
use App\Models\Diploma;
use App\Models\Enrollment;
use App\Models\Enrolment;
use App\Models\Group;
use App\Models\InstructorScope;
use App\Models\PlatformSetting;
use App\Models\Student;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Assessment Notifications integration: connects the assessment lifecycle
 * (publish, result release) to the EXISTING InAppNotificationService — no
 * new notification framework. Recipient resolution for publish mirrors
 * Assessment::scopeVisibleToStudent() (G-1) exactly: assigned Groups' active
 * members only, or — with zero assigned groups — the same Student-role
 * population sendToRoles() already uses elsewhere in this controller.
 */
class AssessmentNotificationTest extends TestCase
{
    use RefreshDatabase;

    // ==================== A: publish — group-scoped recipients ====================

    public function test_publish_notifies_only_active_members_of_the_single_assigned_group(): void
    {
        [$memberUser, $member] = $this->student('member');
        [, $dropped] = $this->student('dropped');
        [$outsideUser, $outside] = $this->student('outside');

        $group = $this->group('Cohort A');
        $otherGroup = $this->group('Cohort B');
        $this->enroll($member, $group, 'active');
        $this->enroll($dropped, $group, 'dropped'); // inactive enrollment — must NOT be notified
        $this->enroll($outside, $otherGroup, 'active'); // active, but in a different (unassigned) group

        $assessment = $this->draftAssessment();
        $assessment->groups()->sync([$group->id]);

        $this->publishAsAcademic($assessment)->assertOk();

        $notification = UserNotification::query()->where('user_id', $memberUser->id)->sole();
        $this->assertSame('announcement', $notification->type);
        $this->assertSame("New assessment assigned: {$assessment->title}", $notification->title);
        $this->assertSame('assessments', $notification->data['page']);
        $this->assertSame($assessment->id, $notification->data['params']['assessmentId']);

        $this->assertDatabaseCount('user_notifications', 1);
        $this->assertDatabaseMissing('user_notifications', ['user_id' => $outsideUser->id]);
    }

    public function test_publish_notifies_a_student_in_multiple_assigned_groups_only_once(): void
    {
        [$user, $student] = $this->student('multi');
        $groupA = $this->group('Cohort A');
        $groupB = $this->group('Cohort B');
        $this->enroll($student, $groupA, 'active');
        $this->enroll($student, $groupB, 'active');

        $assessment = $this->draftAssessment();
        $assessment->groups()->sync([$groupA->id, $groupB->id]);

        $this->publishAsAcademic($assessment)->assertOk();

        $this->assertSame(1, UserNotification::query()->where('user_id', $user->id)->count());
    }

    // ==================== B: publish — no assigned groups ====================

    public function test_publish_with_no_assigned_groups_notifies_the_globally_eligible_student_population(): void
    {
        [$userA] = $this->student('a');
        [$userB] = $this->student('b');

        $assessment = $this->draftAssessment(); // zero groups synced

        $this->publishAsAcademic($assessment)->assertOk();

        $this->assertDatabaseHas('user_notifications', ['user_id' => $userA->id, 'type' => 'announcement']);
        $this->assertDatabaseHas('user_notifications', ['user_id' => $userB->id, 'type' => 'announcement']);
    }

    // ==================== A/B: publish idempotency ====================

    public function test_repeated_publish_attempts_cannot_duplicate_the_notification(): void
    {
        [$user, $student] = $this->student('repeat');
        $group = $this->group('Cohort A');
        $this->enroll($student, $group, 'active');

        $assessment = $this->draftAssessment();
        $assessment->groups()->sync([$group->id]);

        $this->publishAsAcademic($assessment)->assertOk();
        $this->assertSame(1, UserNotification::query()->where('user_id', $user->id)->count());

        // The endpoint's own status guard already blocks a second call while
        // status stays `published` — proving the notification code path is
        // genuinely unreachable a second time, not merely deduplicated.
        $this->postJson("/api/assessments/{$assessment->id}/publish")->assertStatus(422);

        $this->assertSame(1, UserNotification::query()->where('user_id', $user->id)->count());
    }

    // ==================== Result release ====================

    public function test_releasing_a_result_sends_exactly_one_grade_notification(): void
    {
        [$assessment, $studentUser] = $this->releasableAssessment();

        $this->releaseAsAcademic($assessment)->assertOk();

        $notification = UserNotification::query()->where('user_id', $studentUser->id)->sole();
        $this->assertSame('grade', $notification->type);
        $this->assertSame('Assessment result released', $notification->title);
        $this->assertSame("Your result for {$assessment->title} is now available.", $notification->message);
        $this->assertSame('results', $notification->data['page']);
        $this->assertSame($assessment->id, $notification->data['params']['assessmentId']);
    }

    public function test_repeated_result_release_does_not_duplicate_the_notification(): void
    {
        [$assessment, $studentUser] = $this->releasableAssessment();

        $this->releaseAsAcademic($assessment)->assertOk();
        $this->assertSame(1, UserNotification::query()->where('user_id', $studentUser->id)->where('type', 'grade')->count());

        // Same assessment, same attempt — a real repeated release call.
        $this->releaseAsAcademic($assessment)->assertOk();

        $this->assertSame(1, UserNotification::query()->where('user_id', $studentUser->id)->where('type', 'grade')->count());
    }

    public function test_student_result_is_hidden_before_release_and_visible_after(): void
    {
        [$assessment, $studentUser] = $this->releasableAssessment();

        Sanctum::actingAs($studentUser, ['*']);
        $before = $this->getJson('/api/student/results')->assertOk();
        $this->assertCount(0, $before->json('data.items'));

        $this->releaseAsAcademic($assessment)->assertOk();

        Sanctum::actingAs($studentUser, ['*']);
        $after = $this->getJson('/api/student/results')->assertOk();
        $this->assertCount(1, $after->json('data.items'));
        $this->assertSame($assessment->id, $after->json('data.items.0.assessment_id'));
    }

    // ==================== Result release — Instructor authorization/scope ====================

    public function test_instructor_can_release_a_fully_graded_assessment_within_their_scope(): void
    {
        $instructor = $this->createInstructor();
        [, $student] = $this->student('in-scope');
        $this->grantInstructorScope($instructor, $student);
        [$assessment, $attempt] = $this->releasableAssessmentAttempt($student, graded: true);

        Sanctum::actingAs($instructor, ['*']);
        $this->postJson("/api/instructor/assessments/{$assessment->id}/release-results")->assertOk();

        $this->assertNotNull($attempt->fresh()->released_at);
    }

    public function test_instructor_receives_403_for_an_assessment_outside_their_scope(): void
    {
        $instructor = $this->createInstructor();
        [, $student] = $this->student('out-of-scope');
        // Deliberately no grantInstructorScope() call.
        [$assessment, $attempt] = $this->releasableAssessmentAttempt($student, graded: true);

        Sanctum::actingAs($instructor, ['*']);
        $this->postJson("/api/instructor/assessments/{$assessment->id}/release-results")->assertStatus(403);

        $this->assertNull($attempt->fresh()->released_at);
    }

    public function test_instructor_cannot_release_an_assessment_with_an_ungraded_relevant_attempt(): void
    {
        $instructor = $this->createInstructor();
        [, $gradedStudent] = $this->student('graded-half');
        [, $ungradedStudent] = $this->student('ungraded-half');
        $this->grantInstructorScope($instructor, $gradedStudent);
        $this->grantInstructorScope($instructor, $ungradedStudent);

        $assessment = Assessment::query()->create([
            'created_by' => User::factory()->create()->id,
            'title' => 'Partially Graded Exam '.uniqid(),
            'type' => 'course_exam',
            'status' => 'published',
            'is_graded' => true,
            'attempt_limit' => 1,
            'duration_minutes' => 30,
        ]);
        $form = AssessmentForm::query()->create([
            'assessment_id' => $assessment->id,
            'form_index' => 1,
            'version' => '1',
            'deterministic_seed' => 'release-partial-'.uniqid(),
        ]);
        $gradedAttempt = Attempt::query()->create([
            'assessment_id' => $assessment->id,
            'form_id' => $form->id,
            'student_id' => $gradedStudent->id,
            'started_at' => now(),
            'submitted_at' => now(),
            'state' => 'submitted',
            'attempt_number' => 1,
            'graded_at' => now(),
        ]);
        $ungradedAttempt = Attempt::query()->create([
            'assessment_id' => $assessment->id,
            'form_id' => $form->id,
            'student_id' => $ungradedStudent->id,
            'started_at' => now(),
            'submitted_at' => now(),
            'state' => 'submitted',
            'attempt_number' => 1,
            'graded_at' => null,
        ]);

        Sanctum::actingAs($instructor, ['*']);
        $this->postJson("/api/instructor/assessments/{$assessment->id}/release-results")->assertStatus(422);

        // Neither attempt was released — grading incomplete blocks the
        // whole assessment, never a partial release.
        $this->assertNull($gradedAttempt->fresh()->released_at);
        $this->assertNull($ungradedAttempt->fresh()->released_at);
        $this->assertDatabaseCount('assessment_result_releases', 0);
    }

    // ==================== Global kill switch ====================

    public function test_notifications_disabled_setting_suppresses_both_publish_and_release_notifications(): void
    {
        PlatformSetting::query()->updateOrCreate(['key' => 'notifications_enabled'], ['value' => false]);

        [$user, $student] = $this->student('killswitch');
        $group = $this->group('Cohort A');
        $this->enroll($student, $group, 'active');
        $assessment = $this->draftAssessment();
        $assessment->groups()->sync([$group->id]);
        $this->publishAsAcademic($assessment)->assertOk();

        [$releasable, $releasableStudentUser] = $this->releasableAssessment();
        $this->releaseAsAcademic($releasable)->assertOk();

        $this->assertDatabaseCount('user_notifications', 0);
    }

    // ==================== helpers ====================

    private function student(string $suffix): array
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);
        $student = Student::query()->create([
            'user_id' => $user->id,
            'external_id' => 'NOTIF-'.$suffix.'-'.$user->id,
            'full_name' => 'Notification Student '.$suffix,
            'status' => 'active',
        ]);

        return [$user, $student];
    }

    private function group(string $name): Group
    {
        return Group::query()->create(['name' => $name, 'status' => 'active']);
    }

    private function enroll(Student $student, Group $group, string $status): Enrollment
    {
        return Enrollment::query()->create([
            'student_id' => $student->id,
            'group_id' => $group->id,
            'status' => $status,
            'enrolled_at' => now(),
        ]);
    }

    private function academic(): User
    {
        $academic = User::factory()->create();
        $academic->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);

        return $academic;
    }

    /** Ungraded (practice_quiz) so publish() skips blueprint/forms readiness checks entirely. */
    private function draftAssessment(array $overrides = []): Assessment
    {
        $creator = User::factory()->create();
        $creator->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);

        return Assessment::query()->create(array_merge([
            'created_by' => $creator->id,
            'title' => 'Notification Test Assessment '.uniqid(),
            'type' => 'practice_quiz',
            'status' => 'draft',
            'is_graded' => false,
            'form_count' => 1,
            'attempt_limit' => 1,
            'duration_minutes' => 30,
        ], $overrides));
    }

    private function publishAsAcademic(Assessment $assessment)
    {
        Sanctum::actingAs($this->academic(), ['*']);

        return $this->postJson("/api/assessments/{$assessment->id}/publish");
    }

    /** @return array{0: Assessment, 1: User} */
    private function releasableAssessment(): array
    {
        $creator = User::factory()->create();
        $assessment = Assessment::query()->create([
            'created_by' => $creator->id,
            'title' => 'Release Notification Exam '.uniqid(),
            'type' => 'course_exam',
            'status' => 'published',
            'is_graded' => true,
            'attempt_limit' => 1,
            'duration_minutes' => 30,
        ]);
        $form = AssessmentForm::query()->create([
            'assessment_id' => $assessment->id,
            'form_index' => 1,
            'version' => '1',
            'deterministic_seed' => 'release-notif-'.uniqid(),
        ]);
        [$studentUser, $student] = $this->student('release-'.uniqid());
        Attempt::query()->create([
            'assessment_id' => $assessment->id,
            'form_id' => $form->id,
            'student_id' => $student->id,
            'started_at' => now(),
            'submitted_at' => now(),
            'state' => 'submitted',
            'attempt_number' => 1,
            // Release now requires grading to be complete (see
            // AssessmentReleaseController::release()) — this attempt
            // represents an already-fully-graded submission ready for
            // release, so graded_at must be set for these tests to still
            // exercise the release path they're named for.
            'graded_at' => now(),
        ]);

        return [$assessment, $studentUser];
    }

    private function releaseAsAcademic(Assessment $assessment)
    {
        Sanctum::actingAs($this->academic(), ['*']);

        return $this->postJson("/api/instructor/assessments/{$assessment->id}/release-results");
    }

    private function createInstructor(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::INSTRUCTOR->value);

        return $user;
    }

    /** Same InstructorScope (CRM course/group) setup InstructorStudentAttemptsTest already uses. */
    private function grantInstructorScope(User $instructor, Student $student): void
    {
        $diploma = Diploma::query()->firstOrCreate(
            ['crm_external_id' => 'DIP-REL-'.$instructor->id],
            ['name' => 'Release Test Diploma', 'is_active' => true]
        );
        $course = Course::query()->firstOrCreate(
            ['crm_external_id' => 'CRS-REL-'.$instructor->id],
            ['diploma_id' => $diploma->id, 'name' => 'Release Test Course', 'is_active' => true]
        );
        $crmGroup = CrmGroup::query()->firstOrCreate(
            ['crm_external_id' => 'GRP-REL-'.$instructor->id],
            ['course_id' => $course->id, 'name' => 'Release Test Group', 'is_active' => true]
        );
        Enrolment::query()->firstOrCreate(
            ['student_id' => $student->id, 'crm_group_id' => $crmGroup->id],
            ['crm_external_id' => 'ENR-REL-'.$student->id, 'status' => 'enrolled']
        );
        InstructorScope::query()->firstOrCreate(
            ['instructor_id' => $instructor->id, 'course_id' => $course->id, 'crm_group_id' => $crmGroup->id]
        );
    }

    /** @return array{0: Assessment, 1: Attempt} */
    private function releasableAssessmentAttempt(Student $student, bool $graded): array
    {
        $assessment = Assessment::query()->create([
            'created_by' => User::factory()->create()->id,
            'title' => 'Release Scope Exam '.uniqid(),
            'type' => 'course_exam',
            'status' => 'published',
            'is_graded' => true,
            'attempt_limit' => 1,
            'duration_minutes' => 30,
        ]);
        $form = AssessmentForm::query()->create([
            'assessment_id' => $assessment->id,
            'form_index' => 1,
            'version' => '1',
            'deterministic_seed' => 'release-scope-'.uniqid(),
        ]);
        $attempt = Attempt::query()->create([
            'assessment_id' => $assessment->id,
            'form_id' => $form->id,
            'student_id' => $student->id,
            'started_at' => now(),
            'submitted_at' => now(),
            'state' => 'submitted',
            'attempt_number' => 1,
            'graded_at' => $graded ? now() : null,
        ]);

        return [$assessment, $attempt];
    }
}
