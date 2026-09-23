<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\Assessment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Incremental-load fix (Assessment Builder): AssessmentManagementController
 * ::index() used to ->get() the requester's ENTIRE assessment set in one
 * response. This suite covers the ->paginate() conversion — same
 * page/per_page convention and {items, meta} shape as
 * QuestionReviewController::index() already uses (see
 * QuestionReviewBulkPaginationAuditTest's own "Step 9: pagination" cases,
 * which this mirrors) — while confirming nothing else about the endpoint's
 * contract moved: instructor scoping, ordering, the `types` payload, and the
 * individual assessment resource shape are all unchanged.
 */
class AssessmentManagementApiTest extends TestCase
{
    use RefreshDatabase;

    private function instructor(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::INSTRUCTOR->value);

        return $user;
    }

    private function academic(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);

        return $user;
    }

    private function assessmentPayload(): array
    {
        return [
            'title' => 'SQL Practice Quiz',
            'type' => 'practice_quiz',
            'form_count' => 1,
            'randomize_item_order' => true,
            'randomize_option_order' => true,
            'duration_minutes' => 30,
            'attempt_limit' => 3,
            'result_selection_rule' => 'highest',
            'result_release_mode' => 'immediate',
        ];
    }

    private function makeAssessment(User $creator, array $overrides = []): Assessment
    {
        return Assessment::query()->create([
            ...$this->assessmentPayload(),
            'created_by' => $creator->id,
            'is_graded' => false,
            'status' => 'draft',
            ...$overrides,
        ]);
    }

    // ==================== 1 & 3: default pagination + metadata ====================

    public function test_default_page_and_per_page_match_the_question_review_listing_convention(): void
    {
        $academic = $this->academic();
        $this->makeAssessment($academic, ['title' => 'Only one']);
        Sanctum::actingAs($academic, ['*']);

        $this->getJson('/api/assessments')->assertOk()
            ->assertJsonPath('data.meta.current_page', 1)
            ->assertJsonPath('data.meta.per_page', 20)
            ->assertJsonPath('data.meta.total', 1)
            ->assertJsonPath('data.meta.last_page', 1);
    }

    public function test_pagination_metadata_and_paging_through_multiple_pages(): void
    {
        $academic = $this->academic();
        for ($i = 0; $i < 25; $i++) {
            $this->makeAssessment($academic, ['title' => "Assessment {$i}"]);
        }
        Sanctum::actingAs($academic, ['*']);

        $first = $this->getJson('/api/assessments?per_page=10')->assertOk();
        $first->assertJsonPath('data.meta.per_page', 10)
            ->assertJsonPath('data.meta.current_page', 1)
            ->assertJsonPath('data.meta.total', 25)
            ->assertJsonPath('data.meta.last_page', 3);
        $this->assertCount(10, $first->json('data.items'));

        $second = $this->getJson('/api/assessments?per_page=10&page=2')->assertOk();
        $second->assertJsonPath('data.meta.current_page', 2);
        $this->assertCount(10, $second->json('data.items'));

        $third = $this->getJson('/api/assessments?per_page=10&page=3')->assertOk();
        $third->assertJsonPath('data.meta.current_page', 3);
        $this->assertCount(5, $third->json('data.items'));

        // No overlap between pages, and every assessment is reachable exactly once.
        $firstIds = collect($first->json('data.items'))->pluck('id');
        $secondIds = collect($second->json('data.items'))->pluck('id');
        $thirdIds = collect($third->json('data.items'))->pluck('id');
        $this->assertEmpty($firstIds->intersect($secondIds));
        $this->assertEmpty($secondIds->intersect($thirdIds));
        $this->assertEmpty($firstIds->intersect($thirdIds));
        $this->assertCount(25, $firstIds->merge($secondIds)->merge($thirdIds)->unique());
    }

    // ==================== 2: custom page/per_page, capped ====================

    public function test_per_page_is_capped_at_one_hundred(): void
    {
        $academic = $this->academic();
        $this->makeAssessment($academic);
        Sanctum::actingAs($academic, ['*']);

        $this->getJson('/api/assessments?per_page=500')->assertOk()
            ->assertJsonPath('data.meta.per_page', 100);
    }

    public function test_per_page_below_one_is_floored_to_one(): void
    {
        $academic = $this->academic();
        $this->makeAssessment($academic);
        Sanctum::actingAs($academic, ['*']);

        $this->getJson('/api/assessments?per_page=0')->assertOk()
            ->assertJsonPath('data.meta.per_page', 1);
    }

    // ==================== 4: instructor scoping preserved ====================

    public function test_instructor_scoping_still_applies_page_by_page(): void
    {
        $mine = $this->instructor();
        $other = $this->instructor();

        $this->makeAssessment($mine, ['title' => 'Mine 1']);
        $this->makeAssessment($mine, ['title' => 'Mine 2']);
        $this->makeAssessment($other, ['title' => 'Theirs 1']);
        $this->makeAssessment($other, ['title' => 'Theirs 2']);
        $this->makeAssessment($other, ['title' => 'Theirs 3']);

        Sanctum::actingAs($mine, ['*']);

        $response = $this->getJson('/api/assessments?per_page=1')->assertOk();
        $response->assertJsonPath('data.meta.total', 2); // only $mine's 2, never $other's 5 total (2+3)

        $titles = collect($this->getJson('/api/assessments')->assertOk()->json('data.items'))->pluck('title');
        $this->assertEqualsCanonicalizing(['Mine 1', 'Mine 2'], $titles->all());
    }

    public function test_academic_administrator_sees_every_instructors_assessments_across_pages(): void
    {
        $academic = $this->academic();
        $a = $this->instructor();
        $b = $this->instructor();
        $this->makeAssessment($a, ['title' => 'From A']);
        $this->makeAssessment($b, ['title' => 'From B']);

        Sanctum::actingAs($academic, ['*']);

        $this->getJson('/api/assessments')->assertOk()
            ->assertJsonPath('data.meta.total', 2);
    }

    // ==================== 5: `types` payload preserved ====================

    public function test_types_remains_available_alongside_the_paginated_items(): void
    {
        $academic = $this->academic();
        $this->makeAssessment($academic);
        Sanctum::actingAs($academic, ['*']);

        $response = $this->getJson('/api/assessments')->assertOk();
        $types = collect($response->json('data.types'))->pluck('value');

        $this->assertContains('practice_quiz', $types->all());
        $this->assertContains('course_exam', $types->all());
        $this->assertNotEmpty($response->json('data.types'));
    }

    // ==================== 6: individual resource shape unchanged ====================

    public function test_individual_assessment_resource_shape_is_unchanged(): void
    {
        $academic = $this->academic();
        $assessment = $this->makeAssessment($academic, ['title' => 'Shape Check']);
        Sanctum::actingAs($academic, ['*']);

        $response = $this->getJson('/api/assessments')->assertOk();
        $item = collect($response->json('data.items'))->firstWhere('id', $assessment->id);

        $this->assertNotNull($item);
        $this->assertSame('Shape Check', $item['title']);
        $this->assertSame('practice_quiz', $item['type']);
        $this->assertSame('draft', $item['status']);
        $this->assertArrayHasKey('creator', $item);
        $this->assertArrayHasKey('groups', $item);
        $this->assertArrayHasKey('form_count', $item);
    }

    // ==================== Ordering preserved ====================

    public function test_ordering_stays_most_recently_created_first(): void
    {
        $academic = $this->academic();

        // created_at isn't mass-assignable on Assessment, so the clock
        // itself is moved between the two creates — the same approach
        // GenerateAssessmentAiBatchJobTest already uses — rather than
        // relying on two same-second creates to sort deterministically.
        Carbon::setTestNow('2026-01-01 09:00:00');
        $older = $this->makeAssessment($academic, ['title' => 'Older']);

        Carbon::setTestNow('2026-01-02 09:00:00');
        $newer = $this->makeAssessment($academic, ['title' => 'Newer']);
        Carbon::setTestNow();

        Sanctum::actingAs($academic, ['*']);

        $items = $this->getJson('/api/assessments')->assertOk()->json('data.items');

        $this->assertSame($newer->id, $items[0]['id']);
        $this->assertSame($older->id, $items[1]['id']);
    }
}
