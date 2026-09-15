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
 * AttemptLifecycleService::selectForm() — group-scoped form resolution.
 * Replaces the old round-robin-by-attempt-count behavior entirely for a
 * group-assigned assessment; a zero-assigned-group assessment keeps its
 * historical single-default-form behavior (see AttemptLifecycleApiTest's
 * own updated round-robin-removal test for that half).
 */
class AttemptFormResolutionTest extends TestCase
{
    use RefreshDatabase;

    private function student(string $suffix): array
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);
        $student = Student::query()->create([
            'user_id' => $user->id,
            'external_id' => 'FORM-RESOLUTION-' . $suffix . '-' . $user->id,
            'full_name' => 'Form Resolution Student ' . $suffix,
            'status' => 'active',
        ]);

        return [$user, $student];
    }

    private function group(string $name): Group
    {
        return Group::create(['name' => $name, 'status' => 'active']);
    }

    private function enroll(Student $student, Group $group): Enrollment
    {
        return Enrollment::create(['student_id' => $student->id, 'group_id' => $group->id, 'status' => 'active', 'enrolled_at' => now()]);
    }

    /** A published, graded assessment with one form per $groups (in order), each mapped to its own group. */
    private function assessmentWithGroupForms(array $groups): Assessment
    {
        $creator = User::factory()->create();
        $assessment = Assessment::create([
            'created_by' => $creator->id,
            'title' => 'Form Resolution Exam',
            'type' => 'course_exam',
            'status' => 'published',
            'is_graded' => true,
            'attempt_limit' => 1,
            'duration_minutes' => 30,
        ]);
        $assessment->groups()->sync(collect($groups)->pluck('id')->all());

        foreach ($groups as $index => $group) {
            $topic = Topic::create(['name' => "Form Resolution Topic {$index} " . uniqid(), 'is_active' => true]);
            $question = Question::create([
                'created_by' => $creator->id, 'topic_id' => $topic->id, 'source' => 'human_authored',
                'status' => 'approved', 'difficulty' => 'easy', 'mark' => 2, 'language' => 'en',
                'type' => 'single_choice', 'content' => "Form for {$group->name}",
                'options' => ['A', 'B'], 'correct_answer' => ['B'],
            ]);
            $form = AssessmentForm::create([
                'assessment_id' => $assessment->id, 'form_index' => $index + 1,
                'version' => (string) ($index + 1), 'deterministic_seed' => 'form-resolution-' . $index,
            ]);
            $form->formQuestions()->create([
                'question_id' => $question->id, 'position' => 1,
                'question_snapshot' => [
                    'content' => "Form for {$group->name}", 'type' => 'single_choice',
                    'options' => ['A', 'B'], 'answer_key' => ['B'], 'marks' => 2,
                ],
                'points' => 2,
            ]);
            AssessmentGroupForm::create(['assessment_id' => $assessment->id, 'group_id' => $group->id, 'assessment_form_id' => $form->id]);
        }

        return $assessment->fresh();
    }

    // Student in Group A gets Form A / Student in Group B gets Form B
    public function test_students_get_the_form_mapped_to_their_own_group(): void
    {
        $groupA = $this->group('Group A');
        $groupB = $this->group('Group B');
        $assessment = $this->assessmentWithGroupForms([$groupA, $groupB]);
        $formA = AssessmentGroupForm::where('group_id', $groupA->id)->value('assessment_form_id');
        $formB = AssessmentGroupForm::where('group_id', $groupB->id)->value('assessment_form_id');

        [$userA, $studentA] = $this->student('A');
        $this->enroll($studentA, $groupA);
        [$userB, $studentB] = $this->student('B');
        $this->enroll($studentB, $groupB);

        Sanctum::actingAs($userA, ['*']);
        $a = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")->assertCreated();
        $this->assertSame($formA, $a->json('data.form_id'));

        Sanctum::actingAs($userB, ['*']);
        $b = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")->assertCreated();
        $this->assertSame($formB, $b->json('data.form_id'));

        $this->assertNotSame($formA, $formB);
    }

    // no round-robin based on attempt number for group-based assessments
    public function test_a_students_repeat_attempts_always_use_their_own_groups_form_not_a_round_robin(): void
    {
        $groupA = $this->group('Group A');
        $groupB = $this->group('Group B');
        $assessment = $this->assessmentWithGroupForms([$groupA, $groupB]);
        $assessment->update(['attempt_limit' => 2]);
        $formA = AssessmentGroupForm::where('group_id', $groupA->id)->value('assessment_form_id');

        [$user, $student] = $this->student('C');
        $this->enroll($student, $groupA);
        Sanctum::actingAs($user, ['*']);

        $first = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")->assertCreated();
        $this->assertSame($formA, $first->json('data.form_id'));
        $this->postJson('/api/student/attempts/' . $first->json('data.id') . '/submit')->assertOk();

        $second = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")->assertCreated();
        $this->assertSame($formA, $second->json('data.form_id'), 'Every attempt for this student must use their own group\'s mapped form, never round-robin to Form B.');
    }

    // student in multiple assigned groups causing ambiguity is rejected clearly
    public function test_a_student_in_more_than_one_assigned_group_is_rejected_with_a_clear_error(): void
    {
        $groupA = $this->group('Group A');
        $groupB = $this->group('Group B');
        $assessment = $this->assessmentWithGroupForms([$groupA, $groupB]);

        [$user, $student] = $this->student('D');
        $this->enroll($student, $groupA);
        $this->enroll($student, $groupB);
        Sanctum::actingAs($user, ['*']);

        $this->postJson("/api/student/assessments/{$assessment->id}/attempts")
            ->assertStatus(422)
            ->assertJsonPath('message', 'This assessment is misconfigured: you belong to more than one of its assigned groups, so no single form can be resolved. Contact an administrator.');

        $this->assertDatabaseCount('attempts', 0);
    }

    // A group with no mapped form yet is rejected clearly (never falls back to another form).
    public function test_a_group_with_no_mapped_form_is_rejected_and_never_falls_back(): void
    {
        $groupA = $this->group('Group A');
        $groupB = $this->group('Group B');
        // Only groupA gets its mapping built by the fixture — build the
        // assessment with a single group, then add the unmapped group after.
        $assessment = $this->assessmentWithGroupForms([$groupA]);
        $assessment->groups()->sync([$groupA->id, $groupB->id]);

        [$user, $student] = $this->student('E');
        $this->enroll($student, $groupB);
        Sanctum::actingAs($user, ['*']);

        $this->postJson("/api/student/assessments/{$assessment->id}/attempts")
            ->assertStatus(422)
            ->assertJsonPath('message', 'No exam form has been assigned to your group yet. Contact an administrator.');

        $this->assertDatabaseCount('attempts', 0);
    }

    // zero-group assessment gets its single default form
    public function test_zero_assigned_groups_uses_the_single_default_form(): void
    {
        $assessment = $this->assessmentWithGroupForms([]); // no groups synced, no forms created by the helper
        $creator = User::find($assessment->created_by);
        $topic = Topic::create(['name' => 'Default Form Topic ' . uniqid(), 'is_active' => true]);
        $question = Question::create([
            'created_by' => $creator->id, 'topic_id' => $topic->id, 'source' => 'human_authored',
            'status' => 'approved', 'difficulty' => 'easy', 'mark' => 2, 'language' => 'en',
            'type' => 'single_choice', 'content' => 'Default form question',
            'options' => ['A', 'B'], 'correct_answer' => ['B'],
        ]);
        $form = AssessmentForm::create(['assessment_id' => $assessment->id, 'form_index' => 1, 'version' => '1', 'deterministic_seed' => 'default-1']);
        $form->formQuestions()->create([
            'question_id' => $question->id, 'position' => 1,
            'question_snapshot' => ['content' => 'Default form question', 'type' => 'single_choice', 'options' => ['A', 'B'], 'answer_key' => ['B'], 'marks' => 2],
            'points' => 2,
        ]);

        [$user] = $this->student('F');
        Sanctum::actingAs($user, ['*']);

        $response = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")->assertCreated();
        $this->assertSame($form->id, $response->json('data.form_id'));
    }

    // existing in-progress attempt resumes its original form even if the group-form mapping later changes
    public function test_an_in_progress_attempt_resumes_its_original_form_even_after_the_mapping_changes(): void
    {
        $groupA = $this->group('Group A');
        $groupB = $this->group('Group B');
        $assessment = $this->assessmentWithGroupForms([$groupA, $groupB]);
        $formA = AssessmentGroupForm::where('group_id', $groupA->id)->value('assessment_form_id');
        $formB = AssessmentGroupForm::where('group_id', $groupB->id)->value('assessment_form_id');

        [$user, $student] = $this->student('G');
        $this->enroll($student, $groupA);
        Sanctum::actingAs($user, ['*']);

        $started = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")->assertCreated();
        $this->assertSame($formA, $started->json('data.form_id'));

        // Re-map Group A to Form B (e.g. an Academic Admin corrects the
        // assignment) — the already-started attempt must NOT change. Group
        // B's own mapping is cleared first so the swap doesn't collide with
        // the one-form-per-group unique constraint.
        AssessmentGroupForm::where('group_id', $groupB->id)->delete();
        AssessmentGroupForm::where('group_id', $groupA->id)->update(['assessment_form_id' => $formB]);

        $resumed = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")->assertOk();
        $this->assertSame($started->json('data.id'), $resumed->json('data.id'));
        $this->assertSame($formA, $resumed->json('data.form_id'), "An already-started attempt's form must never change.");
    }
}
