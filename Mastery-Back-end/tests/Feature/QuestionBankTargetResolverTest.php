<?php

namespace Tests\Feature;

use App\Exceptions\QuestionBankTargetException;
use App\Models\AcademicNode;
use App\Models\Topic;
use App\Services\AI\QuestionBankTargetResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class QuestionBankTargetResolverTest extends TestCase
{
    use RefreshDatabase;

    private function resolver(): QuestionBankTargetResolver
    {
        return app(QuestionBankTargetResolver::class);
    }

    private function diploma(string $title = 'AI'): AcademicNode
    {
        return AcademicNode::query()->create(['level' => 'diploma', 'title' => $title, 'status' => 'active']);
    }

    private function topic(AcademicNode $diploma, string $name, int $displayOrder): Topic
    {
        return Topic::query()->create([
            'name' => $name,
            'diploma_node_id' => $diploma->id,
            'kind' => 'topic',
            'status' => 'active',
            'display_order' => $displayOrder,
        ]);
    }

    private function seedModule(string $slug, int $moduleId, string $name): void
    {
        DB::table('modules')->insert([
            'diploma_id' => $slug,
            'module_id' => $moduleId,
            'module_name' => $name,
            'updated_at' => now(),
        ]);
    }

    private function seedSession(string $slug, int $moduleId, string $sessionId): void
    {
        DB::table('sessions_chatbot')->insert([
            'diploma_id' => $slug,
            'module_id' => $moduleId,
            'session_id' => $sessionId,
            'session_name' => "Session {$sessionId}",
            'updated_at' => now(),
        ]);
    }

    public function test_maps_a_topic_to_diploma_module_and_requested_sessions(): void
    {
        $diploma = $this->diploma('AI');
        $this->seedModule('ai', 2, 'Generative AI Overview');
        $this->seedSession('ai', 2, '2_0');
        $this->seedSession('ai', 2, '2_1');
        $topic = $this->topic($diploma, 'Generative AI Overview', 2);

        $target = $this->resolver()->forTopic($topic, ['2_0']);

        $this->assertSame('ai', $target->diplomaId);
        $this->assertSame('2', $target->moduleId);
        $this->assertSame('Generative AI Overview', $target->moduleName);
        $this->assertSame(['2_0'], $target->sessionIds);
    }

    public function test_empty_requested_sessions_means_all_module_sessions(): void
    {
        $diploma = $this->diploma('AI');
        $this->seedModule('ai', 1, 'Intro');
        $this->seedSession('ai', 1, '1_0');
        $topic = $this->topic($diploma, 'Intro', 1);

        $this->assertSame([], $this->resolver()->forTopic($topic)->sessionIds);
    }

    public function test_matching_display_order_and_name_is_accepted(): void
    {
        $diploma = $this->diploma('AI');
        $this->seedModule('ai', 3, 'Transformers');
        $topic = $this->topic($diploma, 'Transformers', 3);

        $this->assertSame('3', $this->resolver()->forTopic($topic)->moduleId);
    }

    public function test_safe_name_fallback_when_display_order_points_nowhere(): void
    {
        // display_order 99 matches no module id; the topic name is unique.
        $diploma = $this->diploma('AI');
        $this->seedModule('ai', 3, 'Transformers');
        $topic = $this->topic($diploma, 'Transformers', 99);

        $this->assertSame('3', $this->resolver()->forTopic($topic)->moduleId);
    }

    public function test_safe_name_fallback_when_topic_has_no_display_order(): void
    {
        $diploma = $this->diploma('AI');
        $this->seedModule('ai', 2, 'RAG Pipelines');
        $topic = $this->topic($diploma, 'RAG Pipelines', 0);

        $this->assertSame('2', $this->resolver()->forTopic($topic)->moduleId);
    }

    public function test_conflicting_display_order_and_name_does_not_resolve_to_the_wrong_module(): void
    {
        $diploma = $this->diploma('AI');
        $this->seedModule('ai', 3, 'Transformers');
        $this->seedModule('ai', 5, 'RAG Pipelines');
        // display_order says module 3, but the topic name matches module 5.
        $topic = $this->topic($diploma, 'RAG Pipelines', 3);

        try {
            $this->resolver()->forTopic($topic);
            $this->fail('Expected QuestionBankTargetException');
        } catch (QuestionBankTargetException $e) {
            $this->assertSame('module_mismatch', $e->reason);
        }
    }

    public function test_stale_topic_name_against_a_real_module_id_is_rejected(): void
    {
        $diploma = $this->diploma('AI');
        // The module at position 3 was renamed after the topic was created.
        $this->seedModule('ai', 3, 'Transformers (revised)');
        $topic = $this->topic($diploma, 'Transformers', 3);

        try {
            $this->resolver()->forTopic($topic);
            $this->fail('Expected QuestionBankTargetException');
        } catch (QuestionBankTargetException $e) {
            $this->assertSame('module_mismatch', $e->reason);
        }
    }

    public function test_ambiguous_name_without_an_order_signal_is_rejected(): void
    {
        $diploma = $this->diploma('AI');
        $this->seedModule('ai', 1, 'Foundations');
        $this->seedModule('ai', 2, 'Foundations');
        $topic = $this->topic($diploma, 'Foundations', 0);

        try {
            $this->resolver()->forTopic($topic);
            $this->fail('Expected QuestionBankTargetException');
        } catch (QuestionBankTargetException $e) {
            $this->assertSame('ambiguous_module', $e->reason);
        }
    }

    public function test_throws_when_topic_has_no_diploma_node(): void
    {
        $topic = Topic::query()->create(['name' => 'Orphan', 'kind' => 'topic', 'status' => 'active']);

        try {
            $this->resolver()->forTopic($topic);
            $this->fail('Expected QuestionBankTargetException');
        } catch (QuestionBankTargetException $e) {
            $this->assertSame('no_diploma_node', $e->reason);
        }
    }

    public function test_throws_when_no_ingested_module_matches_the_topic(): void
    {
        $diploma = $this->diploma('AI');
        $topic = $this->topic($diploma, 'Nothing ingested', 1);

        try {
            $this->resolver()->forTopic($topic);
            $this->fail('Expected QuestionBankTargetException');
        } catch (QuestionBankTargetException $e) {
            $this->assertSame('no_module', $e->reason);
        }
    }

    public function test_throws_when_requested_sessions_are_outside_the_module(): void
    {
        $diploma = $this->diploma('AI');
        $this->seedModule('ai', 1, 'Intro');
        $this->seedSession('ai', 1, '1_0');
        $topic = $this->topic($diploma, 'Intro', 1);

        try {
            $this->resolver()->forTopic($topic, ['9_9']);
            $this->fail('Expected QuestionBankTargetException');
        } catch (QuestionBankTargetException $e) {
            $this->assertSame('sessions_outside_module', $e->reason);
        }
    }
}
