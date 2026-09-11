<?php

namespace Tests\Feature;

use App\Enums\QuestionStatus;
use App\Enums\RoleEnum;
use App\Models\Question;
use App\Models\Topic;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Phase QB-UX-1/2 Part A: GET /api/questions server-side pagination, search,
 * and filters (type/difficulty/source/status/topic_id/search), replacing the
 * previous unpaginated get() QB-UX-0 audited.
 */
class QuestionListingApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class, RolePermissionSeeder::class]);
    }

    public function test_listing_is_paginated_server_side(): void
    {
        [$admin, $topic] = $this->adminAndTopic();
        $this->makeQuestions($admin, $topic, 25);
        Sanctum::actingAs($admin, ['*']);

        $first = $this->getJson('/api/questions?per_page=10')->assertOk();
        $this->assertCount(10, $first->json('data.items'));
        $this->assertSame(1, $first->json('data.meta.current_page'));
        $this->assertSame(10, $first->json('data.meta.per_page'));
        $this->assertSame(25, $first->json('data.meta.total'));
        $this->assertSame(3, $first->json('data.meta.last_page'));

        $second = $this->getJson('/api/questions?per_page=10&page=2')->assertOk();
        $this->assertCount(10, $second->json('data.items'));
        $this->assertSame(2, $second->json('data.meta.current_page'));

        $firstIds = collect($first->json('data.items'))->pluck('id');
        $secondIds = collect($second->json('data.items'))->pluck('id');
        $this->assertEmpty($firstIds->intersect($secondIds), 'page 1 and page 2 must not overlap');
    }

    public function test_per_page_is_bounded(): void
    {
        [$admin, $topic] = $this->adminAndTopic();
        $this->makeQuestions($admin, $topic, 3);
        Sanctum::actingAs($admin, ['*']);

        $huge = $this->getJson('/api/questions?per_page=99999')->assertOk();
        $this->assertLessThanOrEqual(100, $huge->json('data.meta.per_page'));

        $zero = $this->getJson('/api/questions?per_page=0')->assertOk();
        $this->assertGreaterThanOrEqual(1, $zero->json('data.meta.per_page'));
    }

    public function test_search_filters_by_question_content(): void
    {
        [$admin, $topic] = $this->adminAndTopic();
        $this->question($admin, $topic, ['content' => 'What is the capital of France?']);
        $this->question($admin, $topic, ['content' => 'Explain binary search complexity.']);
        Sanctum::actingAs($admin, ['*']);

        $response = $this->getJson('/api/questions?search=binary+search')->assertOk();
        $items = $response->json('data.items');
        $this->assertCount(1, $items);
        $this->assertStringContainsString('binary search', strtolower($items[0]['text']));
    }

    public function test_type_filter_is_server_side(): void
    {
        [$admin, $topic] = $this->adminAndTopic();
        $this->question($admin, $topic, ['type' => 'numeric']);
        $this->question($admin, $topic, ['type' => 'true_false']);
        Sanctum::actingAs($admin, ['*']);

        $response = $this->getJson('/api/questions?type=numeric')->assertOk();
        $items = $response->json('data.items');
        $this->assertCount(1, $items);
        $this->assertSame('numeric', $items[0]['type']);
    }

    public function test_difficulty_filter_is_server_side(): void
    {
        [$admin, $topic] = $this->adminAndTopic();
        $this->question($admin, $topic, ['difficulty' => 'hard']);
        $this->question($admin, $topic, ['difficulty' => 'easy']);
        Sanctum::actingAs($admin, ['*']);

        $response = $this->getJson('/api/questions?difficulty=hard')->assertOk();
        $items = $response->json('data.items');
        $this->assertCount(1, $items);
        $this->assertSame('hard', $items[0]['difficulty']);
    }

    public function test_source_filter_is_server_side(): void
    {
        [$admin, $topic] = $this->adminAndTopic();
        $this->question($admin, $topic, ['source' => 'ai', 'status' => QuestionStatus::IN_REVIEW->value]);
        $this->question($admin, $topic, ['source' => 'human']);
        Sanctum::actingAs($admin, ['*']);

        $response = $this->getJson('/api/questions?source=ai')->assertOk();
        $items = $response->json('data.items');
        $this->assertCount(1, $items);
        $this->assertSame('ai', $items[0]['source']);
    }

    public function test_status_filter_is_server_side(): void
    {
        [$admin, $topic] = $this->adminAndTopic();
        $this->question($admin, $topic, ['status' => QuestionStatus::APPROVED->value]);
        $this->question($admin, $topic, ['status' => QuestionStatus::REJECTED->value]);
        Sanctum::actingAs($admin, ['*']);

        $response = $this->getJson('/api/questions?status=rejected')->assertOk();
        $items = $response->json('data.items');
        $this->assertCount(1, $items);
        $this->assertSame('rejected', $items[0]['status']);
    }

    public function test_topic_filter_is_server_side(): void
    {
        [$admin, $topic] = $this->adminAndTopic();
        $otherTopic = Topic::create(['name' => 'Other Topic']);
        $this->question($admin, $topic, []);
        $this->question($admin, $otherTopic, []);
        Sanctum::actingAs($admin, ['*']);

        $response = $this->getJson("/api/questions?topic_id={$topic->id}")->assertOk();
        $items = $response->json('data.items');
        $this->assertCount(1, $items);
        $this->assertSame($topic->id, $items[0]['topic_id']);
    }

    public function test_invalid_filter_values_are_rejected(): void
    {
        [$admin] = $this->adminAndTopic();
        Sanctum::actingAs($admin, ['*']);

        $this->getJson('/api/questions?status=not_a_real_status')->assertStatus(422);
        $this->getJson('/api/questions?type=not_a_real_type')->assertStatus(422);
        $this->getJson('/api/questions?difficulty=impossible')->assertStatus(422);
        $this->getJson('/api/questions?source=impossible')->assertStatus(422);
    }

    public function test_default_listing_excludes_archived_and_retired(): void
    {
        [$admin, $topic] = $this->adminAndTopic();
        $approved = $this->question($admin, $topic, ['status' => QuestionStatus::APPROVED->value]);
        $this->question($admin, $topic, ['status' => QuestionStatus::ARCHIVED->value]);
        $this->question($admin, $topic, ['status' => QuestionStatus::RETIRED->value]);
        Sanctum::actingAs($admin, ['*']);

        $response = $this->getJson('/api/questions')->assertOk();
        $ids = collect($response->json('data.items'))->pluck('id');

        $this->assertTrue($ids->contains($approved->id));
        $this->assertCount(1, $ids);
    }

    public function test_explicit_retired_filter_still_returns_retired_questions(): void
    {
        [$admin, $topic] = $this->adminAndTopic();
        $retired = $this->question($admin, $topic, ['status' => QuestionStatus::RETIRED->value]);
        Sanctum::actingAs($admin, ['*']);

        $response = $this->getJson('/api/questions?status=retired')->assertOk();
        $items = $response->json('data.items');
        $this->assertCount(1, $items);
        $this->assertSame($retired->id, $items[0]['id']);
    }

    public function test_explicit_archived_filter_still_returns_archived_questions(): void
    {
        [$admin, $topic] = $this->adminAndTopic();
        $archived = $this->question($admin, $topic, ['status' => QuestionStatus::ARCHIVED->value]);
        Sanctum::actingAs($admin, ['*']);

        $response = $this->getJson('/api/questions?status=archived')->assertOk();
        $items = $response->json('data.items');
        $this->assertCount(1, $items);
        $this->assertSame($archived->id, $items[0]['id']);
    }

    private function adminAndTopic(): array
    {
        $admin = User::factory()->create();
        $admin->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);
        $topic = Topic::create(['name' => 'Listing Topic']);

        return [$admin, $topic];
    }

    private function makeQuestions(User $creator, Topic $topic, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->question($creator, $topic, ['content' => "Generated question #{$i}"]);
        }
    }

    private function question(User $creator, Topic $topic, array $overrides): Question
    {
        return Question::create(array_merge([
            'created_by' => $creator->id,
            'topic_id' => $topic->id,
            'type' => 'numeric',
            'difficulty' => 'easy',
            'language' => 'en',
            'source' => 'human',
            'content' => 'What is two plus two?',
            'correct_answer' => ['correct' => 4],
            'default_points' => 1,
            'status' => QuestionStatus::DRAFT->value,
        ], $overrides));
    }
}
