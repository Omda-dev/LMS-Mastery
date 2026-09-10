<?php

namespace Tests\Feature;

use App\Models\AcademicNode;
use App\Services\AI\DiplomaSlugResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DiplomaSlugResolverTest extends TestCase
{
    use RefreshDatabase;

    private function resolver(): DiplomaSlugResolver
    {
        return app(DiplomaSlugResolver::class);
    }

    private function diploma(string $title): AcademicNode
    {
        return AcademicNode::query()->create([
            'level' => 'diploma',
            'title' => $title,
            'status' => 'active',
        ]);
    }

    private function seedModule(string $diplomaSlug, int $moduleId = 1, string $name = 'Module'): void
    {
        DB::table('modules')->insert([
            'diploma_id' => $diplomaSlug,
            'module_id' => $moduleId,
            'module_name' => $name,
            'updated_at' => now(),
        ]);
    }

    public function test_resolves_to_the_slug_the_ingested_data_actually_uses(): void
    {
        $this->seedModule('ai');

        $this->assertSame('ai', $this->resolver()->forNode($this->diploma('AI')));
    }

    public function test_full_stack_resolves_to_ingested_full_stack_slug(): void
    {
        $this->seedModule('full_stack');

        $this->assertSame('full_stack', $this->resolver()->forNode($this->diploma('Full Stack')));
    }

    public function test_testing_diploma_collapses_to_ai_like_the_chatbot(): void
    {
        // The chatbot normalises "testing" -> "ai" on write, so ingested data is under "ai".
        $this->seedModule('ai');

        $this->assertSame('ai', $this->resolver()->forNode($this->diploma('Testing')));
    }

    public function test_finds_legacy_ai_mastery_convention_by_normalisation_equivalence(): void
    {
        $this->seedModule('ai_mastery');

        $this->assertSame('ai_mastery', $this->resolver()->forNode($this->diploma('AI')));
    }

    public function test_finds_legacy_fullstack_mastery_convention_by_loose_match(): void
    {
        $this->seedModule('fullstack_mastery');

        $this->assertSame('fullstack_mastery', $this->resolver()->forNode($this->diploma('Full Stack')));
    }

    public function test_deterministic_fallback_preserves_known_conventions_when_no_data(): void
    {
        // No modules / sessions_chatbot / documents rows at all.
        $this->assertSame('ai', $this->resolver()->forNode($this->diploma('AI')));
        $this->assertSame('full_stack', $this->resolver()->forNode($this->diploma('Full Stack')));
        $this->assertSame('ai', $this->resolver()->forNode($this->diploma('Testing')));
    }

    public function test_ingested_data_wins_over_the_fallback(): void
    {
        // Fallback for "Full Stack" would be "full_stack"; ingested data says otherwise.
        $this->seedModule('fullstack_mastery');

        $this->assertSame('fullstack_mastery', $this->resolver()->forNode($this->diploma('Full Stack')));
    }
}
