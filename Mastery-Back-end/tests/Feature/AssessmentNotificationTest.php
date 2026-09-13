<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\Assessment;
use App\Models\AssessmentForm;
use App\Models\Attempt;
use App\Models\Enrollment;
use App\Models\Group;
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
        ]);

        return [$assessment, $studentUser];
    }

    private function releaseAsAcademic(Assessment $assessment)
    {
        Sanctum::actingAs($this->academic(), ['*']);

        return $this->postJson("/api/instructor/assessments/{$assessment->id}/release-results");
    }
}
