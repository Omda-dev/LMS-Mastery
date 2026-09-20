<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\AcademicNode;
use App\Models\AcademicScopeAssignment;
use App\Models\Group;
use App\Models\LearningMaterial;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ChatApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_send_chat_message(): void
    {
        $this->postJson('/api/chat', ['message' => 'Hello'])->assertUnauthorized();
    }

    public function test_message_is_required(): void
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);
        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/chat', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['message']);
    }

    public function test_authenticated_student_can_send_chat_message(): void
    {
        Http::fake([
            'http://127.0.0.1:8001/chat' => Http::response([
                'reply' => 'Photosynthesis converts light into energy.',
                'model_version' => 'test-model',
                'token_count' => 12,
            ], 200),
        ]);

        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);
        $student = Student::query()->create([
            'user_id' => $user->id,
            'external_id' => 'STD-CHAT-'.$user->id,
            'full_name' => $user->name,
            'status' => 'active',
        ]);
        $this->assignChatPlacement($user);

        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/chat', ['message' => 'What is photosynthesis?'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.reply', 'Photosynthesis converts light into energy.');

        $this->assertDatabaseHas('chat_messages', [
            'student_id' => $student->id,
            'role' => 'user',
            'content' => 'What is photosynthesis?',
        ]);
        $this->assertDatabaseHas('chat_logs', [
            'student_id' => $student->id,
            'model_version' => 'test-model',
            'token_count' => 12,
        ]);

        Http::assertSent(function ($request) use ($student) {
            return $request->url() === 'http://127.0.0.1:8001/chat'
                && $request['message'] === 'What is photosynthesis?'
                && $request['student_id'] === $student->id
                && array_key_exists('thread_id', $request->data())
                && array_key_exists('group_id', $request->data())
                && array_key_exists('diploma_id', $request->data())
                && array_key_exists('diploma_name', $request->data())
                && array_key_exists('group_name', $request->data());
        });
    }

    public function test_instructor_cannot_send_chat_message(): void
    {
        $instructor = User::factory()->create();
        $instructor->assignRole(RoleEnum::INSTRUCTOR->value);
        Sanctum::actingAs($instructor, ['*']);

        $this->postJson('/api/chat', ['message' => 'Hello'])
            ->assertForbidden();
    }

    public function test_chat_log_stores_cited_material_ids_from_chatbot(): void
    {
        $citations = [
            'Module 2 — Session 2 LLM Internals.pptx.pdf',
            'Module 2 — Session 1 Transformer Fundamentals.pptx.pdf',
        ];

        Http::fake([
            'http://127.0.0.1:8001/chat' => Http::response([
                'reply' => 'An LLM predicts the next token.',
                'cited_material_ids' => $citations,
            ], 200),
        ]);

        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);
        $student = Student::query()->create([
            'user_id' => $user->id,
            'external_id' => 'STD-CHAT-CITE-'.$user->id,
            'full_name' => $user->name,
            'status' => 'active',
        ]);
        $this->assignChatPlacement($user);

        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/chat', ['message' => 'what is llm'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.reply', 'An LLM predicts the next token.');

        $this->assertEquals(
            $citations,
            \App\Models\ChatLog::query()->where('student_id', $student->id)->value('cited_material_ids')
        );
    }

    public function test_chat_response_resolves_cited_material_to_download_link(): void
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);
        Student::query()->create([
            'user_id' => $user->id,
            'external_id' => 'STD-CHAT-SOURCE-'.$user->id,
            'full_name' => $user->name,
            'status' => 'active',
        ]);
        $this->assignChatPlacement($user);
        $diplomaId = AcademicScopeAssignment::query()->where('user_id', $user->id)->value('diploma_node_id');
        $material = LearningMaterial::query()->create([
            'uploaded_by' => $user->id,
            'name' => 'SQL Joins Guide',
            'original_name' => 'sql-joins.pdf',
            'disk' => 'local',
            'path' => 'learning-materials/sql-joins.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 1024,
            'status' => 'indexed',
            'diploma_node_id' => $diplomaId,
        ]);

        Http::fake([
            'http://127.0.0.1:8001/chat' => Http::response([
                'reply' => 'A LEFT JOIN keeps every row from the left table.',
                'citations' => [['material_id' => (string) $material->id]],
            ]),
        ]);
        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/chat', ['message' => 'Explain LEFT JOIN'])
            ->assertOk()
            ->assertJsonPath('data.sources.0.id', (string) $material->id)
            ->assertJsonPath('data.sources.0.title', 'SQL Joins Guide')
            ->assertJsonPath('data.sources.0.url', '/api/materials/'.$material->id.'/download');
    }

    public function test_chat_response_resolves_compound_citation_label_to_download_link(): void
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);
        Student::query()->create([
            'user_id' => $user->id,
            'external_id' => 'STD-CHAT-LABEL-'.$user->id,
            'full_name' => $user->name,
            'status' => 'active',
        ]);
        $this->assignChatPlacement($user);
        $diplomaId = AcademicScopeAssignment::query()->where('user_id', $user->id)->value('diploma_node_id');
        $material = LearningMaterial::query()->create([
            'uploaded_by' => $user->id,
            'name' => 'SQL Joins Guide',
            'original_name' => 'sql-joins.pdf',
            'disk' => 'local',
            'path' => 'learning-materials/sql-joins.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 1024,
            'status' => 'indexed',
            'diploma_node_id' => $diplomaId,
        ]);

        Http::fake([
            'http://127.0.0.1:8001/chat' => Http::response([
                'reply' => 'A LEFT JOIN keeps every row from the left table.',
                'cited_material_ids' => ['Module 1 — Session 1 — sql-joins.pdf'],
                'sources' => ['Module 1 — Session 1 — sql-joins.pdf'],
            ]),
        ]);
        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/chat', ['message' => 'Explain LEFT JOIN'])
            ->assertOk()
            ->assertJsonPath('data.sources.0.id', (string) $material->id)
            ->assertJsonPath('data.sources.0.title', 'sql-joins.pdf')
            ->assertJsonPath('data.sources.0.url', '/api/materials/'.$material->id.'/download');
    }

    public function test_chatbot_outage_returns_bad_gateway(): void
    {
        Http::fake([
            'http://127.0.0.1:8001/chat' => Http::response(['error' => 'down'], 500),
        ]);

        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);
        $this->assignChatPlacement($user);
        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/chat', ['message' => 'Hello'])
            ->assertStatus(502)
            ->assertJsonPath('success', false);
    }

    public function test_chat_payload_is_forwarded_to_the_chatbot(): void
    {
        Http::fake([
            'http://127.0.0.1:8001/chat' => Http::response(['reply' => 'ok'], 200),
        ]);

        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);
        $student = Student::query()->create([
            'user_id' => $user->id,
            'external_id' => 'STD-CHAT-FWD-'.$user->id,
            'full_name' => $user->name,
            'status' => 'active',
        ]);
        $diploma = AcademicNode::query()->create([
            'level' => 'diploma',
            'title' => 'Data Analysis Diploma',
            'status' => 'active',
        ]);
        $group = Group::query()->create([
            'name' => 'DA-01',
            'academic_node_id' => $diploma->id,
            'status' => 'active',
        ]);
        AcademicScopeAssignment::query()->create([
            'user_id' => $user->id,
            'diploma_node_id' => $diploma->id,
            'group_id' => $group->id,
        ]);

        Sanctum::actingAs($user, ['*']);

        $threadId = 'thread-123';

        $this->postJson('/api/chat', [
            'thread_id' => $threadId,
            'group_id' => '11111111-1111-1111-1111-111111111111',
            'diploma_id' => '22222222-2222-2222-2222-222222222222',
            'message' => 'Hello',
        ])->assertOk();

        Http::assertSent(function ($request) use ($student, $threadId, $diploma, $group) {
            return $request->url() === 'http://127.0.0.1:8001/chat'
                && $request['student_id'] === $student->id
                && $request['thread_id'] === $threadId
                && ($request['group_id'] === $group->id || $request['group_id'] === $group->name)
                && ($request['diploma_id'] === $diploma->id || str_contains((string) $request['diploma_id'], 'data_analysis'))
                && $request['group_name'] === 'DA-01'
                && $request['diploma_name'] === 'Data Analysis Diploma'
                && $request['message'] === 'Hello';
        });
    }

    public function test_instructor_cannot_read_out_of_scope_chat_history(): void
    {
        $studentUser = User::factory()->create();
        $studentUser->assignRole(RoleEnum::STUDENT->value);
        $student = Student::query()->create([
            'user_id' => $studentUser->id,
            'external_id' => 'STD-CHAT-SCOPE-'.$studentUser->id,
            'full_name' => $studentUser->name,
            'status' => 'active',
        ]);

        $instructor = User::factory()->create();
        $instructor->assignRole(RoleEnum::INSTRUCTOR->value);
        Sanctum::actingAs($instructor, ['*']);

        $this->getJson('/api/chat/history?student_id='.$student->id)
            ->assertForbidden();
    }

    public function test_student_without_diploma_and_group_cannot_use_chat(): void
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);
        Student::query()->create([
            'user_id' => $user->id,
            'external_id' => 'STD-CHAT-NONE-'.$user->id,
            'full_name' => $user->name,
            'status' => 'active',
        ]);
        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/chat', ['message' => 'Hello'])
            ->assertForbidden()
            ->assertJsonPath('success', false);
    }

    private function assignChatPlacement(User $user): void
    {
        $diploma = AcademicNode::query()->create([
            'level' => 'diploma',
            'title' => 'Assigned Diploma',
            'status' => 'active',
        ]);
        $group = Group::query()->create([
            'name' => 'Assigned Group',
            'academic_node_id' => $diploma->id,
            'status' => 'active',
        ]);
        AcademicScopeAssignment::query()->create([
            'user_id' => $user->id,
            'diploma_node_id' => $diploma->id,
            'group_id' => $group->id,
        ]);
    }
}
