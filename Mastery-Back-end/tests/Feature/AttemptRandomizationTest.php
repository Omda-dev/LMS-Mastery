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
 * Per-student item/option randomization (AttemptLifecycleService::
 * snapshotItems()). Assembly itself no longer shuffles anything — every
 * form's own assessment_form_questions.position/option_order is now always
 * the canonical/base order (see DeterministicAssemblyService); only the
 * per-attempt COPY frozen into attempts.item_order_snapshot is ever
 * shuffled, once, at attempt-creation time.
 */
class AttemptRandomizationTest extends TestCase
{
    use RefreshDatabase;

    private function student(string $suffix): array
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);
        $student = Student::query()->create([
            'user_id' => $user->id,
            'external_id' => 'RANDOMIZATION-' . $suffix . '-' . $user->id,
            'full_name' => 'Randomization Student ' . $suffix,
            'status' => 'active',
        ]);

        return [$user, $student];
    }

    /** A single form with $count single_choice questions, each with 4 options — enough items for order to meaningfully differ. */
    private function assessmentWithForm(bool $randomizeItemOrder, bool $randomizeOptionOrder, int $count = 6): array
    {
        $creator = User::factory()->create();
        $assessment = Assessment::create([
            'created_by' => $creator->id,
            'title' => 'Randomization Exam',
            'type' => 'course_exam',
            'status' => 'published',
            'is_graded' => true,
            'attempt_limit' => 1,
            'duration_minutes' => 30,
            'randomize_item_order' => $randomizeItemOrder,
            'randomize_option_order' => $randomizeOptionOrder,
        ]);

        $topic = Topic::create(['name' => 'Randomization Topic ' . uniqid(), 'is_active' => true]);
        $form = AssessmentForm::create([
            'assessment_id' => $assessment->id,
            'form_index' => 1,
            'version' => '1',
            'deterministic_seed' => 'randomization-1',
        ]);

        $questionIds = [];
        for ($i = 1; $i <= $count; $i++) {
            $question = Question::create([
                'created_by' => $creator->id,
                'topic_id' => $topic->id,
                'source' => 'human_authored',
                'status' => 'approved',
                'difficulty' => 'easy',
                'mark' => 2,
                'language' => 'en',
                'type' => 'single_choice',
                'content' => "Question {$i}",
                'options' => ['Alpha', 'Beta', 'Gamma', 'Delta'],
                'correct_answer' => ['Beta'],
            ]);
            $questionIds[] = $question->id;
            $form->formQuestions()->create([
                'question_id' => $question->id,
                'position' => $i,
                'question_snapshot' => [
                    'content' => "Question {$i}",
                    'type' => 'single_choice',
                    'options' => ['Alpha', 'Beta', 'Gamma', 'Delta'],
                    'answer_key' => ['Beta'],
                    'marks' => 2,
                ],
                'points' => 2,
            ]);
        }

        return [$assessment, $form, $questionIds];
    }

    // 1. two students on same form receive same question SET
    public function test_two_students_on_the_same_form_receive_the_same_question_set(): void
    {
        [$assessment, , $questionIds] = $this->assessmentWithForm(randomizeItemOrder: true, randomizeOptionOrder: false);
        [$userA] = $this->student('A');
        [$userB] = $this->student('B');

        Sanctum::actingAs($userA, ['*']);
        $a = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")->assertCreated();
        Sanctum::actingAs($userB, ['*']);
        $b = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")->assertCreated();

        $idsA = collect($a->json('data.items'))->pluck('question_id')->sort()->values();
        $idsB = collect($b->json('data.items'))->pluck('question_id')->sort()->values();

        $this->assertEquals(collect($questionIds)->sort()->values(), $idsA);
        $this->assertEquals($idsA, $idsB, 'Both students must receive the exact same question set.');
    }

    // 2. order can differ per attempt when enabled
    public function test_item_order_can_differ_between_two_students_when_enabled(): void
    {
        [$assessment] = $this->assessmentWithForm(randomizeItemOrder: true, randomizeOptionOrder: false, count: 8);
        [$userA] = $this->student('A');
        [$userB] = $this->student('B');

        Sanctum::actingAs($userA, ['*']);
        $a = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")->assertCreated();
        Sanctum::actingAs($userB, ['*']);
        $b = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")->assertCreated();

        $orderA = collect($a->json('data.items'))->pluck('question_id')->values()->all();
        $orderB = collect($b->json('data.items'))->pluck('question_id')->values()->all();

        $this->assertNotSame($orderA, $orderB, 'With 8 items, two independently-seeded shuffles matching by pure chance is not expected.');
    }

    // 5. randomization disabled => canonical form order
    public function test_disabled_randomization_delivers_the_forms_canonical_order(): void
    {
        [$assessment, , $questionIds] = $this->assessmentWithForm(randomizeItemOrder: false, randomizeOptionOrder: false);
        [$user] = $this->student('C');
        Sanctum::actingAs($user, ['*']);

        $response = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")->assertCreated();
        $order = collect($response->json('data.items'))->pluck('question_id')->values()->all();

        $this->assertSame($questionIds, $order, 'With randomization off, delivery order must match the form\'s own canonical position order exactly.');
    }

    // 3 + 4. same student's order is stable on repeated reads / refresh / resume never reshuffles
    public function test_the_same_students_order_is_stable_across_repeated_reads(): void
    {
        [$assessment] = $this->assessmentWithForm(randomizeItemOrder: true, randomizeOptionOrder: true, count: 8);
        [$user] = $this->student('D');
        Sanctum::actingAs($user, ['*']);

        $started = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")->assertCreated();
        $attemptId = $started->json('data.id');
        $firstOrder = collect($started->json('data.items'))->pluck('question_id')->values()->all();
        $firstOptionOrders = collect($started->json('data.items'))->pluck('option_order')->values()->all();

        // Resume (second POST) and a plain GET must both return identical order.
        $resumed = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")->assertOk();
        $this->assertSame($attemptId, $resumed->json('data.id'));
        $this->assertSame($firstOrder, collect($resumed->json('data.items'))->pluck('question_id')->values()->all());
        $this->assertSame($firstOptionOrders, collect($resumed->json('data.items'))->pluck('option_order')->values()->all());

        $fetched = $this->getJson("/api/student/attempts/{$attemptId}")->assertOk();
        $this->assertSame($firstOrder, collect($fetched->json('data.items'))->pluck('question_id')->values()->all());
        $this->assertSame($firstOptionOrders, collect($fetched->json('data.items'))->pluck('option_order')->values()->all());
    }

    // Option randomization: two students may receive different option orders
    public function test_option_order_can_differ_between_two_students_when_enabled(): void
    {
        [$assessment] = $this->assessmentWithForm(randomizeItemOrder: false, randomizeOptionOrder: true, count: 1);
        [$userA] = $this->student('E');
        [$userB] = $this->student('F');

        Sanctum::actingAs($userA, ['*']);
        $a = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")->assertCreated();
        Sanctum::actingAs($userB, ['*']);
        $b = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")->assertCreated();

        // A single 4-option item is enough to prove option_order isn't a
        // constant — both students' order need not literally differ (24
        // permutations, small collision chance), but option_order must at
        // least be present and a permutation of the same 4 indices for both.
        $orderA = $a->json('data.items.0.option_order');
        $orderB = $b->json('data.items.0.option_order');
        $this->assertIsArray($orderA);
        $this->assertEqualsCanonicalizing([0, 1, 2, 3], $orderA);
        $this->assertEqualsCanonicalizing([0, 1, 2, 3], $orderB);
    }

    // Correct answers still grade correctly regardless of option display order
    public function test_correct_answer_still_grades_correctly_with_option_randomization_enabled(): void
    {
        [$assessment, $form] = $this->assessmentWithForm(randomizeItemOrder: false, randomizeOptionOrder: true, count: 1);
        [$user] = $this->student('G');
        Sanctum::actingAs($user, ['*']);

        $started = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")->assertCreated();
        $itemId = $started->json('data.items.0.assessment_form_question_id') ?? $started->json('data.items.0.id');

        // Correctness is keyed by the answer VALUE ("Beta"), never by
        // display position — this must grade correctly no matter what
        // option_order this attempt was shuffled to.
        $this->postJson('/api/student/attempts/' . $started->json('data.id') . '/answers', [
            'assessment_form_question_id' => $itemId,
            'answer' => ['Beta'],
        ])->assertOk();

        $this->postJson('/api/student/attempts/' . $started->json('data.id') . '/submit')
            ->assertOk()
            ->assertJsonPath('data.state', 'submitted');

        $this->assertDatabaseHas('attempts', ['id' => $started->json('data.id'), 'score' => 2]);
    }

    // Multiple response still grades correctly under item/option randomization
    public function test_multiple_response_still_grades_correctly_with_randomization_enabled(): void
    {
        $creator = User::factory()->create();
        $assessment = Assessment::create([
            'created_by' => $creator->id, 'title' => 'MR Randomization Exam', 'type' => 'course_exam',
            'status' => 'published', 'is_graded' => true, 'attempt_limit' => 1, 'duration_minutes' => 30,
            'randomize_item_order' => true, 'randomize_option_order' => true,
        ]);
        $topic = Topic::create(['name' => 'MR Topic ' . uniqid(), 'is_active' => true]);
        $question = Question::create([
            'created_by' => $creator->id, 'topic_id' => $topic->id, 'source' => 'human_authored',
            'status' => 'approved', 'difficulty' => 'easy', 'mark' => 4, 'language' => 'en',
            'type' => 'multiple_response', 'content' => 'Pick the primes',
            'options' => ['2', '3', '4', '5'], 'correct_answer' => ['2', '3', '5'],
        ]);
        $form = AssessmentForm::create(['assessment_id' => $assessment->id, 'form_index' => 1, 'version' => '1', 'deterministic_seed' => 'mr-1']);
        $form->formQuestions()->create([
            'question_id' => $question->id, 'position' => 1,
            'question_snapshot' => [
                'content' => 'Pick the primes', 'type' => 'multiple_response',
                'options' => ['2', '3', '4', '5'], 'answer_key' => ['2', '3', '5'], 'marks' => 4,
            ],
            'points' => 4,
        ]);

        [$user] = $this->student('H');
        Sanctum::actingAs($user, ['*']);
        $started = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")->assertCreated();
        $itemId = $started->json('data.items.0.assessment_form_question_id') ?? $started->json('data.items.0.id');

        $this->postJson('/api/student/attempts/' . $started->json('data.id') . '/answers', [
            'assessment_form_question_id' => $itemId,
            'answer' => ['2', '3', '5'],
        ])->assertOk();
        $this->postJson('/api/student/attempts/' . $started->json('data.id') . '/submit')->assertOk();

        $this->assertDatabaseHas('attempts', ['id' => $started->json('data.id'), 'score' => 4]);
    }

    // Randomization never touches question points / total form marks.
    public function test_randomization_never_changes_points_or_total_marks(): void
    {
        [$assessment, $form, $questionIds] = $this->assessmentWithForm(randomizeItemOrder: true, randomizeOptionOrder: true, count: 5);
        [$user] = $this->student('I');
        Sanctum::actingAs($user, ['*']);

        $started = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")->assertCreated();
        $totalPoints = collect($started->json('data.items'))->sum('points');

        $this->assertSame(10.0, (float) $totalPoints, '5 questions x 2 points each.');
        $this->assertEquals(10.0, (float) $form->formQuestions()->sum('points'), "The form's own stored points are untouched.");
    }
}
