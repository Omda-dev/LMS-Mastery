<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\AcademicNode;
use App\Models\AiModule;
use App\Models\ChatbotSession;
use App\Models\Topic;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Covers the diploma-title-to-AiModule-slug normalization fix in
 * AcademicModuleController::index() (see the Question Bank cascading-scope
 * audit/implementation) — AiModule.diploma_id stores a slug computed by the
 * AI ingestion pipeline (strtolower(str_replace(' ', '_', $title))), and
 * this endpoint has to reverse that same transform to resolve a real
 * diploma's UUID/title back to its ingested modules.
 */
class AcademicModuleApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class, RolePermissionSeeder::class]);
        Sanctum::actingAs($this->userWithRole(RoleEnum::INSTRUCTOR), ['*']);
    }

    public function test_multi_word_diploma_title_resolves_to_its_ai_module_slug(): void
    {
        $diploma = $this->diploma('Full Stack');
        AiModule::create(['diploma_id' => 'full_stack', 'module_id' => 1, 'module_name' => 'Module 1 - Full Stack']);

        $this->getJson("/api/academic/modules?diploma_id={$diploma->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Module 1 - Full Stack')
            ->assertJsonPath('data.0.diploma_node_id', $diploma->id);
    }

    public function test_filtering_by_diploma_id_returns_only_that_diplomas_modules(): void
    {
        $fullStack = $this->diploma('Full Stack');
        $webDev = $this->diploma('Web Development');
        AiModule::create(['diploma_id' => 'full_stack', 'module_id' => 1, 'module_name' => 'Module 1 - Full Stack']);
        AiModule::create(['diploma_id' => 'web_development', 'module_id' => 1, 'module_name' => 'Module 1 - Web Dev']);

        $this->getJson("/api/academic/modules?diploma_id={$fullStack->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Module 1 - Full Stack');
    }

    public function test_filtering_excludes_modules_from_other_diplomas(): void
    {
        $fullStack = $this->diploma('Full Stack');
        $webDev = $this->diploma('Web Development');
        AiModule::create(['diploma_id' => 'full_stack', 'module_id' => 1, 'module_name' => 'Module 1 - Full Stack']);
        AiModule::create(['diploma_id' => 'web_development', 'module_id' => 1, 'module_name' => 'Module 1 - Web Dev']);

        $response = $this->getJson("/api/academic/modules?diploma_id={$webDev->id}")->assertOk();
        $names = collect($response->json('data'))->pluck('name')->all();

        $this->assertContains('Module 1 - Web Dev', $names);
        $this->assertNotContains('Module 1 - Full Stack', $names);
    }

    public function test_response_diploma_node_id_is_correctly_populated_for_every_matching_module(): void
    {
        $diploma = $this->diploma('Full Stack');
        AiModule::create(['diploma_id' => 'full_stack', 'module_id' => 1, 'module_name' => 'Module 1']);
        AiModule::create(['diploma_id' => 'full_stack', 'module_id' => 2, 'module_name' => 'Module 2']);

        $response = $this->getJson('/api/academic/modules')->assertOk();
        $matching = collect($response->json('data'))->where('diploma_id', 'full_stack');

        $this->assertCount(2, $matching);
        $matching->each(fn ($module) => $this->assertSame($diploma->id, $module['diploma_node_id']));
    }

    public function test_single_word_diploma_title_still_resolves(): void
    {
        $diploma = $this->diploma('AI');
        AiModule::create(['diploma_id' => 'ai', 'module_id' => 1, 'module_name' => 'Module 1 Generative AI Overview']);

        $this->getJson("/api/academic/modules?diploma_id={$diploma->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.diploma_node_id', $diploma->id);
    }

    public function test_two_word_diploma_title_resolves_via_underscore_slug(): void
    {
        $diploma = $this->diploma('Web Development');
        AiModule::create(['diploma_id' => 'web_development', 'module_id' => 1, 'module_name' => 'Module 1 - Web Dev']);

        $this->getJson("/api/academic/modules?diploma_id={$diploma->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.diploma_node_id', $diploma->id);
    }

    public function test_an_ai_module_with_no_matching_diploma_reports_a_null_diploma_node_id_without_error(): void
    {
        AiModule::create(['diploma_id' => 'orphaned_slug', 'module_id' => 1, 'module_name' => 'Orphan Module']);

        $response = $this->getJson('/api/academic/modules')->assertOk();
        $orphan = collect($response->json('data'))->firstWhere('diploma_id', 'orphaned_slug');

        $this->assertNotNull($orphan);
        $this->assertNull($orphan['diploma_node_id']);
    }

    /**
     * Performance fix #2 (bank/readiness's sibling N+1): the previous
     * per-module Topic::firstOrCreate() is now a single batched
     * select-then-bulk-insert. topic_id must still be a real, persisted
     * Topic row — blueprint rows save it as an actual FK.
     */
    public function test_response_includes_a_persisted_topic_id_for_each_module(): void
    {
        $diploma = $this->diploma('Batching Diploma');
        AiModule::create(['diploma_id' => 'batching_diploma', 'module_id' => 1, 'module_name' => 'Batched Module']);

        $response = $this->getJson("/api/academic/modules?diploma_id={$diploma->id}")->assertOk();
        $topicId = $response->json('data.0.topic_id');

        $this->assertNotNull($topicId);
        $this->assertSame($topicId, $response->json('data.0.id'));
        $this->assertDatabaseHas('topics', [
            'id' => $topicId,
            'diploma_node_id' => $diploma->id,
            'name' => 'Batched Module',
        ]);
    }

    /**
     * The batched insert must remain idempotent across requests, exactly
     * like the original firstOrCreate() call: a second request finds the
     * Topic the first one created instead of inserting a duplicate.
     */
    public function test_topic_ids_are_stable_and_not_duplicated_across_repeated_requests(): void
    {
        $diploma = $this->diploma('Idempotent Diploma');
        AiModule::create(['diploma_id' => 'idempotent_diploma', 'module_id' => 1, 'module_name' => 'Repeated Module']);

        $first = $this->getJson("/api/academic/modules?diploma_id={$diploma->id}")->assertOk();
        $second = $this->getJson("/api/academic/modules?diploma_id={$diploma->id}")->assertOk();

        $this->assertSame($first->json('data.0.topic_id'), $second->json('data.0.topic_id'));
        $this->assertSame(1, Topic::where('name', 'Repeated Module')->count());
    }

    /**
     * Two modules that both have no matching diploma node and share a
     * name resolve to the SAME topic (diploma_node_id=null, name=X is one
     * match key) — mirrors what N separate firstOrCreate() calls would
     * have converged on: whichever module is processed first creates the
     * row, the rest just find it.
     */
    public function test_modules_sharing_the_same_unmatched_diploma_and_name_share_a_single_topic(): void
    {
        AiModule::create(['diploma_id' => 'orphan_slug_a', 'module_id' => 1, 'module_name' => 'Shared Orphan Name']);
        AiModule::create(['diploma_id' => 'orphan_slug_b', 'module_id' => 1, 'module_name' => 'Shared Orphan Name']);

        $response = $this->getJson('/api/academic/modules')->assertOk();
        $matching = collect($response->json('data'))->whereIn('diploma_id', ['orphan_slug_a', 'orphan_slug_b']);

        $this->assertCount(2, $matching);
        $this->assertSame(1, $matching->pluck('topic_id')->unique()->count());
        $this->assertSame(1, Topic::where('name', 'Shared Orphan Name')->count());
    }

    /**
     * Sessions are fetched per module from sessions_chatbot — now via one
     * batched query grouped by (diploma_id, module_id) instead of one
     * query per module. Confirms the response shape and session_id
     * ordering are unaffected by the batching.
     */
    public function test_sessions_for_each_module_are_returned_in_session_id_order(): void
    {
        $diploma = $this->diploma('Sessions Diploma');
        AiModule::create(['diploma_id' => 'sessions_diploma', 'module_id' => 1, 'module_name' => 'Module With Sessions']);
        AiModule::create(['diploma_id' => 'sessions_diploma', 'module_id' => 2, 'module_name' => 'Module Without Sessions']);
        ChatbotSession::create(['diploma_id' => 'sessions_diploma', 'module_id' => 1, 'session_id' => 's2', 'session_name' => 'Second Session']);
        ChatbotSession::create(['diploma_id' => 'sessions_diploma', 'module_id' => 1, 'session_id' => 's1', 'session_name' => 'First Session']);

        $response = $this->getJson("/api/academic/modules?diploma_id={$diploma->id}")->assertOk();
        $withSessions = collect($response->json('data'))->firstWhere('name', 'Module With Sessions');
        $withoutSessions = collect($response->json('data'))->firstWhere('name', 'Module Without Sessions');

        $this->assertSame(['s1', 's2'], collect($withSessions['sessions'])->pluck('session_id')->all());
        $this->assertSame('First Session', $withSessions['sessions'][0]['name']);
        $this->assertSame([], $withoutSessions['sessions']);
    }

    private function diploma(string $title): AcademicNode
    {
        return AcademicNode::create(['level' => 'diploma', 'title' => $title, 'status' => 'active']);
    }

    private function userWithRole(RoleEnum $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role->value);

        return $user;
    }
}
