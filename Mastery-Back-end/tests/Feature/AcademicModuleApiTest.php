<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\AcademicNode;
use App\Models\AiModule;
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
