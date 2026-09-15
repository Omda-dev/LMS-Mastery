<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\Assessment;
use App\Models\AssessmentForm;
use App\Models\AssessmentGroupForm;
use App\Models\Enrollment;
use App\Models\Group;
use App\Models\Question;
use App\Models\Student;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Phase G-1: Assigned Groups becomes a real student access-control rule.
 *
 * - Zero assigned groups: unchanged default, visible to every eligible student.
 * - One or more assigned groups: visible only to a student with an ACTIVE
 *   enrollment (the project's canonical Student<->Group membership, via the
 *   `enrollments` table) in at least one assigned group.
 * - Enforced server-side at index, show, AND new-attempt-start — never only
 *   in the frontend.
 * - An in-progress attempt the student already owns stays resumable even if
 *   group membership changes after it started; only a NEW attempt requires
 *   current eligibility.
 */
class AssessmentGroupAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_assessment_with_no_assigned_groups_is_visible_to_any_student(): void
    {
        [$user] = $this->student();
        [$assessment] = $this->assembledAssessment();
        Sanctum::actingAs($user, ['*']);

        $this->getJson('/api/student/assessments')
            ->assertOk()
            ->assertJsonFragment(['id' => $assessment->id]);

        $this->getJson("/api/student/assessments/{$assessment->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $assessment->id);
    }

    public function test_student_in_the_single_assigned_group_sees_the_assessment(): void
    {
        [$user, $student] = $this->student();
        $group = $this->group('Cohort A');
        $this->enroll($student, $group);
        [$assessment] = $this->assembledAssessment();
        $assessment->groups()->sync([$group->id]);

        Sanctum::actingAs($user, ['*']);

        $this->getJson('/api/student/assessments')
            ->assertOk()
            ->assertJsonFragment(['id' => $assessment->id]);
    }

    public function test_student_in_any_one_of_several_assigned_groups_sees_the_assessment(): void
    {
        [$user, $student] = $this->student();
        $groupA = $this->group('Cohort A');
        $groupB = $this->group('Cohort B');
        $groupC = $this->group('Cohort C');
        $this->enroll($student, $groupB); // member of only the middle group
        [$assessment] = $this->assembledAssessment();
        $assessment->groups()->sync([$groupA->id, $groupB->id, $groupC->id]);

        Sanctum::actingAs($user, ['*']);

        $this->getJson('/api/student/assessments')
            ->assertOk()
            ->assertJsonFragment(['id' => $assessment->id]);
    }

    public function test_student_outside_every_assigned_group_does_not_see_it_in_index(): void
    {
        [$user, $student] = $this->student();
        $assignedGroup = $this->group('Cohort A');
        $otherGroup = $this->group('Cohort B');
        $this->enroll($student, $otherGroup);
        [$assessment] = $this->assembledAssessment();
        $assessment->groups()->sync([$assignedGroup->id]);

        Sanctum::actingAs($user, ['*']);

        $response = $this->getJson('/api/student/assessments')->assertOk();
        $ids = collect($response->json('data.items'))->pluck('id');
        $this->assertNotContains($assessment->id, $ids);
    }

    public function test_outside_student_cannot_fetch_the_assessment_directly(): void
    {
        [$user, $student] = $this->student();
        $assignedGroup = $this->group('Cohort A');
        [$assessment] = $this->assembledAssessment();
        $assessment->groups()->sync([$assignedGroup->id]);
        // $student is enrolled nowhere.

        Sanctum::actingAs($user, ['*']);

        $this->getJson("/api/student/assessments/{$assessment->id}")
            ->assertNotFound();
    }

    public function test_outside_student_cannot_start_an_attempt_via_direct_api_call(): void
    {
        [$user, $student] = $this->student();
        $assignedGroup = $this->group('Cohort A');
        [$assessment] = $this->assembledAssessment();
        $assessment->groups()->sync([$assignedGroup->id]);

        Sanctum::actingAs($user, ['*']);

        $this->postJson("/api/student/assessments/{$assessment->id}/attempts")
            ->assertStatus(422)
            ->assertJsonPath('message', 'This assessment is not available.');

        $this->assertDatabaseCount('attempts', 0);
        $this->assertDatabaseMissing('attempts', [
            'assessment_id' => $assessment->id,
            'student_id' => $student->id,
        ]);
    }

    public function test_assigned_student_can_start_normally(): void
    {
        [$user, $student] = $this->student();
        $group = $this->group('Cohort A');
        $this->enroll($student, $group);
        [$assessment] = $this->assembledAssessment();
        $assessment->groups()->sync([$group->id]);
        $this->mapGroupToForm($assessment, $group);

        Sanctum::actingAs($user, ['*']);

        $this->postJson("/api/student/assessments/{$assessment->id}/attempts")
            ->assertCreated();

        $this->assertDatabaseHas('attempts', [
            'assessment_id' => $assessment->id,
            'student_id' => $student->id,
        ]);
    }

    public function test_in_progress_attempt_remains_resumable_after_group_membership_is_removed(): void
    {
        [$user, $student] = $this->student();
        $group = $this->group('Cohort A');
        $enrollment = $this->enroll($student, $group);
        [$assessment] = $this->assembledAssessment();
        $assessment->groups()->sync([$group->id]);
        $this->mapGroupToForm($assessment, $group);

        Sanctum::actingAs($user, ['*']);

        $started = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")
            ->assertCreated();
        $attemptId = $started->json('data.id');

        // Staff removes the student from the only assigned group.
        $enrollment->update(['status' => 'dropped']);

        // Resuming the SAME in-progress attempt must still succeed.
        $this->postJson("/api/student/assessments/{$assessment->id}/attempts")
            ->assertOk()
            ->assertJsonPath('data.id', $attemptId)
            ->assertJsonPath('data.state', 'in_progress');

        $this->assertDatabaseCount('attempts', 1);
    }

    public function test_another_attempt_cannot_start_after_membership_is_removed_once_the_first_completes(): void
    {
        [$user, $student] = $this->student();
        $group = $this->group('Cohort A');
        $enrollment = $this->enroll($student, $group);
        [$assessment] = $this->assembledAssessment(['attempt_limit' => 2]);
        $assessment->groups()->sync([$group->id]);
        $this->mapGroupToForm($assessment, $group);

        Sanctum::actingAs($user, ['*']);

        $first = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")
            ->assertCreated();
        $this->postJson('/api/student/attempts/' . $first->json('data.id') . '/submit')
            ->assertOk();

        // Now the student is no longer eligible for this assessment.
        $enrollment->update(['status' => 'dropped']);

        $this->postJson("/api/student/assessments/{$assessment->id}/attempts")
            ->assertStatus(422)
            ->assertJsonPath('message', 'This assessment is not available.');

        $this->assertDatabaseCount('attempts', 1);
    }

    private function student(): array
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);
        $student = Student::query()->create([
            'user_id' => $user->id,
            'external_id' => 'GROUPACCESS-' . $user->id,
            'full_name' => 'Group Access Student',
            'status' => 'active',
        ]);

        return [$user, $student];
    }

    private function group(string $name): Group
    {
        return Group::query()->create([
            'name' => $name,
            'status' => 'active',
        ]);
    }

    private function enroll(Student $student, Group $group, string $status = 'active'): Enrollment
    {
        return Enrollment::query()->create([
            'student_id' => $student->id,
            'group_id' => $group->id,
            'status' => $status,
            'enrolled_at' => now(),
        ]);
    }

    /**
     * Group-specific exam versions redesign: once an assessment has assigned
     * groups, a student's group must have an explicit assessment_group_forms
     * mapping before they can start an attempt (AttemptLifecycleService::
     * selectForm()) — this fixture assigns the assessment's own (single)
     * assembled form to $group, mirroring what Form Assembly's Group -> Form
     * UI would persist.
     */
    private function mapGroupToForm(Assessment $assessment, Group $group): void
    {
        $form = $assessment->forms()->firstOrFail();
        AssessmentGroupForm::create([
            'assessment_id' => $assessment->id,
            'group_id' => $group->id,
            'assessment_form_id' => $form->id,
        ]);
    }

    private function assembledAssessment(array $overrides = []): array
    {
        $creator = User::factory()->create();
        $assessment = Assessment::query()->create([
            'created_by' => $creator->id,
            'title' => 'Group-Scoped Exam',
            'type' => 'course_exam',
            'status' => 'published',
            'is_graded' => true,
            'attempt_limit' => 1,
            'duration_minutes' => 30,
            ...$overrides,
        ]);
        [$question, $formQuestion] = $this->addForm($assessment, 1, 'Group scoped question');

        return [$assessment, $question, $formQuestion];
    }

    private function addForm(Assessment $assessment, int $index, string $content): array
    {
        $topic = Topic::query()->create([
            'crm_external_id' => 'GROUP-TOPIC-' . uniqid(),
            'name' => 'Group Access Topic ' . $index,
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
            'deterministic_seed' => 'group-access-' . $index,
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
