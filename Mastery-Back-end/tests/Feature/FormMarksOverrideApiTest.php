<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\Assessment;
use App\Models\AssessmentForm;
use App\Models\Attempt;
use App\Models\Question;
use App\Models\Student;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Manual Override of AI-Allocated Question Marks (completed audit — Form
 * Assembly is the chosen editing surface). Covers
 * PATCH /api/assessments/{assessment}/forms/{form}/marks.
 *
 * Fixtures build the frozen AssessmentFormQuestion state directly (same
 * pattern as AssessmentSpecificMarksTest/AssessmentBlueprintMarkAllocationTest)
 * rather than invoking DeterministicAssemblyService — this feature never
 * touches that service, so exercising it here would be out of scope.
 */
class FormMarksOverrideApiTest extends TestCase
{
    use RefreshDatabase;

    private ?Topic $topic = null;

    private function topic(): Topic
    {
        return $this->topic ??= Topic::query()->create(['name' => 'Marks Override Topic '.uniqid(), 'is_active' => true]);
    }

    private function academicAdmin(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);

        return $user;
    }

    private function instructor(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::INSTRUCTOR->value);

        return $user;
    }

    private function contentReviewer(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::CONTENT_REVIEWER->value);

        return $user;
    }

    private function systemAdministrator(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::SYSTEM_ADMINISTRATOR->value);

        return $user;
    }

    private function studentUser(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);
        Student::query()->create([
            'user_id' => $user->id,
            'external_id' => 'MARKSOV-'.$user->id,
            'full_name' => 'Marks Override Student',
            'status' => 'active',
        ]);

        return $user;
    }

    /**
     * A deliberately sentinel bank-wide default (99) that never matches any
     * per-assessment mark used below, so a test that accidentally reads the
     * wrong column fails loudly instead of passing by coincidence.
     */
    private function singleChoiceQuestion(): Question
    {
        $creator = User::factory()->create();

        return Question::query()->create([
            'created_by' => $creator->id,
            'topic_id' => $this->topic()->id,
            'source' => 'human_authored',
            'status' => 'approved',
            'difficulty' => 'easy',
            'mark' => 99,
            'default_points' => 99,
            'language' => 'en',
            'type' => 'single_choice',
            'content' => 'Marks override fixture question '.uniqid(),
            'options' => ['A', 'B'],
            'correct_answer' => ['correct' => 'A'],
        ]);
    }

    /**
     * @param  list<float>  $points  one entry per form question, in position order
     * @return array{0: Assessment, 1: AssessmentForm, 2: \Illuminate\Support\Collection}
     */
    private function formWithQuestions(array $points, float $totalMarks, ?User $creator = null): array
    {
        $creator ??= User::factory()->create();
        $assessment = Assessment::query()->create([
            'created_by' => $creator->id,
            'title' => 'Marks Override Exam '.uniqid(),
            'type' => 'course_exam',
            'status' => 'published',
            'is_graded' => true,
            'attempt_limit' => 5,
            'duration_minutes' => 30,
        ]);
        $assessment->blueprint()->create(['total_marks' => $totalMarks]);

        $form = AssessmentForm::query()->create([
            'assessment_id' => $assessment->id,
            'form_index' => 1,
            'version' => '1',
            'deterministic_seed' => 'marks-override-'.uniqid(),
        ]);

        $formQuestions = collect();
        foreach (array_values($points) as $index => $mark) {
            $question = $this->singleChoiceQuestion();
            $formQuestions->push($form->formQuestions()->create([
                'question_id' => $question->id,
                'position' => $index + 1,
                'question_snapshot' => [
                    'content' => $question->content,
                    'type' => 'single_choice',
                    'options' => ['A', 'B'],
                    'answer_key' => ['A'],
                    'marks' => $mark,
                ],
                'points' => $mark,
            ]));
        }

        return [$assessment, $form, $formQuestions];
    }

    private function itemsFrom($formQuestions, array $newPoints): array
    {
        return $formQuestions->values()->map(fn ($fq, $index) => [
            'id' => $fq->id,
            'points' => $newPoints[$index],
        ])->all();
    }

    private function endpoint(Assessment $assessment, AssessmentForm $form): string
    {
        return "/api/assessments/{$assessment->id}/forms/{$form->id}/marks";
    }

    // ==================== 1-4: authorization ====================

    public function test_academic_administrator_can_edit_marks(): void
    {
        [$assessment, $form, $fqs] = $this->formWithQuestions([1, 4, 5], 10);
        Sanctum::actingAs($this->academicAdmin(), ['*']);

        $this->patchJson($this->endpoint($assessment, $form), ['items' => $this->itemsFrom($fqs, [1, 2, 7])])
            ->assertOk()
            ->assertJsonPath('data.total_marks', fn ($value) => (float) $value === 10.0);
    }

    public function test_owning_instructor_can_edit_marks(): void
    {
        $owner = $this->instructor();
        [$assessment, $form, $fqs] = $this->formWithQuestions([1, 4, 5], 10, $owner);
        Sanctum::actingAs($owner, ['*']);

        $this->patchJson($this->endpoint($assessment, $form), ['items' => $this->itemsFrom($fqs, [1, 2, 7])])
            ->assertOk();
    }

    public function test_non_owning_instructor_is_forbidden(): void
    {
        [$assessment, $form, $fqs] = $this->formWithQuestions([1, 4, 5], 10);
        Sanctum::actingAs($this->instructor(), ['*']);

        $this->patchJson($this->endpoint($assessment, $form), ['items' => $this->itemsFrom($fqs, [1, 2, 7])])
            ->assertStatus(403);

        $this->assertSame(4.0, (float) $fqs[1]->fresh()->points);
    }

    public function test_content_reviewer_is_forbidden(): void
    {
        [$assessment, $form, $fqs] = $this->formWithQuestions([1, 4, 5], 10);
        Sanctum::actingAs($this->contentReviewer(), ['*']);

        $this->patchJson($this->endpoint($assessment, $form), ['items' => $this->itemsFrom($fqs, [1, 2, 7])])
            ->assertStatus(403);
    }

    public function test_system_administrator_is_forbidden(): void
    {
        [$assessment, $form, $fqs] = $this->formWithQuestions([1, 4, 5], 10);
        Sanctum::actingAs($this->systemAdministrator(), ['*']);

        $this->patchJson($this->endpoint($assessment, $form), ['items' => $this->itemsFrom($fqs, [1, 2, 7])])
            ->assertStatus(403);
    }

    // ==================== 5: form must belong to assessment ====================

    public function test_form_from_a_different_assessment_returns_404(): void
    {
        [$assessmentA] = $this->formWithQuestions([1, 4, 5], 10);
        [, $formB, $fqsB] = $this->formWithQuestions([2, 8], 10);
        Sanctum::actingAs($this->academicAdmin(), ['*']);

        $this->patchJson($this->endpoint($assessmentA, $formB), ['items' => $this->itemsFrom($fqsB, [2, 8])])
            ->assertStatus(404);
    }

    // ==================== 6-9: per-item shape validation ====================

    public function test_an_item_id_belonging_to_another_form_is_rejected(): void
    {
        [$assessmentA, $formA, $fqsA] = $this->formWithQuestions([1, 4, 5], 10);
        [, , $fqsB] = $this->formWithQuestions([2, 8], 10);
        Sanctum::actingAs($this->academicAdmin(), ['*']);

        $items = $this->itemsFrom($fqsA, [1, 2, 7]);
        $items[0]['id'] = $fqsB->first()->id; // foreign id, not on formA

        $this->patchJson($this->endpoint($assessmentA, $formA), ['items' => $items])
            ->assertStatus(422);

        $this->assertSame(1.0, (float) $fqsA->first()->fresh()->points);
    }

    public function test_duplicate_item_ids_are_rejected(): void
    {
        [$assessment, $form, $fqs] = $this->formWithQuestions([1, 4, 5], 10);
        Sanctum::actingAs($this->academicAdmin(), ['*']);

        $items = $this->itemsFrom($fqs, [1, 2, 7]);
        $items[2]['id'] = $items[0]['id']; // duplicate an id

        $this->patchJson($this->endpoint($assessment, $form), ['items' => $items])
            ->assertStatus(422);
    }

    public function test_negative_mark_is_rejected(): void
    {
        [$assessment, $form, $fqs] = $this->formWithQuestions([1, 4, 5], 10);
        Sanctum::actingAs($this->academicAdmin(), ['*']);

        $this->patchJson($this->endpoint($assessment, $form), ['items' => $this->itemsFrom($fqs, [-1, 4, 5])])
            ->assertStatus(422);

        $this->assertSame(1.0, (float) $fqs->first()->fresh()->points);
    }

    public function test_more_than_two_decimal_places_is_rejected(): void
    {
        [$assessment, $form, $fqs] = $this->formWithQuestions([1, 4, 5], 10);
        Sanctum::actingAs($this->academicAdmin(), ['*']);

        $this->patchJson($this->endpoint($assessment, $form), ['items' => $this->itemsFrom($fqs, [1.111, 4, 5])])
            ->assertStatus(422);
    }

    // ==================== 10-13: total-mark validation ====================

    public function test_a_single_question_mark_exceeding_the_assessment_total_is_rejected(): void
    {
        [$assessment, $form, $fqs] = $this->formWithQuestions([1, 4, 5], 10);
        Sanctum::actingAs($this->academicAdmin(), ['*']);

        $this->patchJson($this->endpoint($assessment, $form), ['items' => $this->itemsFrom($fqs, [15, 4, 5])])
            ->assertStatus(422);

        $this->assertSame(1.0, (float) $fqs->first()->fresh()->points);
    }

    public function test_a_sum_below_the_assessment_total_is_rejected(): void
    {
        [$assessment, $form, $fqs] = $this->formWithQuestions([1, 4, 5], 10);
        Sanctum::actingAs($this->academicAdmin(), ['*']);

        $response = $this->patchJson($this->endpoint($assessment, $form), ['items' => $this->itemsFrom($fqs, [1, 2, 3])])
            ->assertStatus(422);
        $this->assertStringContainsString('6.00', $response->json('message'));
        $this->assertStringContainsString('10.00', $response->json('message'));

        $this->assertSame(1.0, (float) $fqs->first()->fresh()->points);
    }

    public function test_a_sum_above_the_assessment_total_is_rejected(): void
    {
        [$assessment, $form, $fqs] = $this->formWithQuestions([1, 4, 5], 10);
        Sanctum::actingAs($this->academicAdmin(), ['*']);

        $this->patchJson($this->endpoint($assessment, $form), ['items' => $this->itemsFrom($fqs, [1, 2, 9])])
            ->assertStatus(422);

        $this->assertSame(1.0, (float) $fqs->first()->fresh()->points);
    }

    /**
     * Exercises decimal handling end to end (1.25 + 2.75 + 6.00 = 10.00,
     * summed and compared in integer cents — never raw float equality).
     */
    public function test_a_valid_decimal_total_is_accepted(): void
    {
        [$assessment, $form, $fqs] = $this->formWithQuestions([1, 4, 5], 10);
        Sanctum::actingAs($this->academicAdmin(), ['*']);

        $this->patchJson($this->endpoint($assessment, $form), ['items' => $this->itemsFrom($fqs, [1.25, 2.75, 6.00])])
            ->assertOk()
            ->assertJsonPath('data.total_marks', fn ($value) => (float) $value === 10.0);
    }

    // ==================== 14-18: correctness of the mutation itself ====================

    public function test_question_banks_default_mark_is_never_changed(): void
    {
        [$assessment, $form, $fqs] = $this->formWithQuestions([1, 4, 5], 10);
        $questionId = $fqs->first()->question_id;
        Sanctum::actingAs($this->academicAdmin(), ['*']);

        $this->patchJson($this->endpoint($assessment, $form), ['items' => $this->itemsFrom($fqs, [1, 2, 7])])->assertOk();

        $this->assertSame(99.0, (float) Question::query()->find($questionId)->default_points);
        $this->assertSame(99.0, (float) Question::query()->find($questionId)->mark);
    }

    public function test_the_same_question_in_another_assessment_is_unaffected(): void
    {
        // formA is the one actually being edited below — its own 3
        // questions are unrelated to $question.
        [$assessmentA, $formA, $fqsA] = $this->formWithQuestions([1, 4, 5], 10);

        // The exact same Question Bank row, independently used in a SECOND,
        // unrelated assessment/form — this is what must stay untouched.
        $question = $this->singleChoiceQuestion();
        $otherAssessment = Assessment::query()->create([
            'created_by' => User::factory()->create()->id,
            'title' => 'Other Assessment '.uniqid(),
            'type' => 'course_exam', 'status' => 'published', 'is_graded' => true,
            'attempt_limit' => 5, 'duration_minutes' => 30,
        ]);
        $otherAssessment->blueprint()->create(['total_marks' => 20]);
        $otherForm = AssessmentForm::query()->create([
            'assessment_id' => $otherAssessment->id, 'form_index' => 1, 'version' => '1',
            'deterministic_seed' => 'other-'.uniqid(),
        ]);
        $otherFq = $otherForm->formQuestions()->create([
            'question_id' => $question->id, 'position' => 1,
            'question_snapshot' => ['content' => $question->content, 'type' => 'single_choice', 'options' => ['A', 'B'], 'answer_key' => ['A'], 'marks' => 20],
            'points' => 20,
        ]);

        Sanctum::actingAs($this->academicAdmin(), ['*']);
        $this->patchJson($this->endpoint($assessmentA, $formA), ['items' => $this->itemsFrom($fqsA, [1, 2, 7])])->assertOk();

        $this->assertSame(20.0, (float) $otherFq->fresh()->points, "Another assessment's independent use of the same question must be unaffected.");
    }

    public function test_sibling_form_is_unaffected(): void
    {
        [$assessment, $formA, $fqsA] = $this->formWithQuestions([1, 4, 5], 10);
        $formB = AssessmentForm::query()->create([
            'assessment_id' => $assessment->id, 'form_index' => 2, 'version' => '2',
            'deterministic_seed' => 'sibling-'.uniqid(),
        ]);
        $questionB = $this->singleChoiceQuestion();
        $fqB = $formB->formQuestions()->create([
            'question_id' => $questionB->id, 'position' => 1,
            'question_snapshot' => ['content' => $questionB->content, 'type' => 'single_choice', 'options' => ['A', 'B'], 'answer_key' => ['A'], 'marks' => 4],
            'points' => 4,
        ]);

        Sanctum::actingAs($this->academicAdmin(), ['*']);
        $this->patchJson($this->endpoint($assessment, $formA), ['items' => $this->itemsFrom($fqsA, [1, 2, 7])])->assertOk();

        $this->assertSame(4.0, (float) $fqB->fresh()->points, 'Editing Form A must affect Form A only (audit section 9).');
    }

    public function test_response_and_snapshot_reflect_the_new_points(): void
    {
        [$assessment, $form, $fqs] = $this->formWithQuestions([1, 4, 5], 10);
        $editedId = $fqs[1]->id;
        Sanctum::actingAs($this->academicAdmin(), ['*']);

        $response = $this->patchJson($this->endpoint($assessment, $form), ['items' => $this->itemsFrom($fqs, [1, 2, 7])])
            ->assertOk();

        $editedItem = collect($response->json('data.items'))->firstWhere('id', $editedId);
        $this->assertEquals(2.0, (float) $editedItem['points']);

        $fresh = $fqs[1]->fresh();
        $this->assertSame(2.0, (float) $fresh->points);
        $this->assertSame(2.0, (float) $fresh->question_snapshot['marks']);
    }

    // ==================== 19: forms_in_use guard ====================

    public function test_a_form_with_any_existing_attempt_cannot_have_its_marks_changed(): void
    {
        [$assessment, $form, $fqs] = $this->formWithQuestions([1, 4, 5], 10);
        $studentUser = $this->studentUser();
        $studentRecord = Student::query()->where('user_id', $studentUser->id)->first();
        Attempt::query()->create([
            'assessment_id' => $assessment->id,
            'form_id' => $form->id,
            'assessment_form_id' => $form->id,
            'student_id' => $studentRecord->id,
            'attempt_number' => 1,
            'state' => 'in_progress',
            'started_at' => now(),
        ]);

        Sanctum::actingAs($this->academicAdmin(), ['*']);
        $this->patchJson($this->endpoint($assessment, $form), ['items' => $this->itemsFrom($fqs, [1, 2, 7])])
            ->assertStatus(422)
            ->assertJsonPath('message', 'This form already has student attempts and its marks can no longer be changed.');

        $this->assertSame(4.0, (float) $fqs[1]->fresh()->points, 'No mutation may occur once any attempt references the form.');
    }

    // ==================== 20-21 ====================

    public function test_a_rejected_update_mutates_nothing_at_all(): void
    {
        [$assessment, $form, $fqs] = $this->formWithQuestions([1, 4, 5], 10);
        Sanctum::actingAs($this->academicAdmin(), ['*']);

        $this->patchJson($this->endpoint($assessment, $form), ['items' => $this->itemsFrom($fqs, [1, 2, 9])]) // sums to 12, invalid
            ->assertStatus(422);

        foreach ($fqs as $index => $fq) {
            $expected = [1, 4, 5][$index];
            $this->assertSame((float) $expected, (float) $fq->fresh()->points);
        }
    }

    public function test_an_unedited_form_preserves_its_original_ai_assigned_points(): void
    {
        [, , $fqs] = $this->formWithQuestions([1, 4, 5], 10);

        $this->assertSame(1.0, (float) $fqs[0]->fresh()->points);
        $this->assertSame(4.0, (float) $fqs[1]->fresh()->points);
        $this->assertSame(5.0, (float) $fqs[2]->fresh()->points);
    }
}
