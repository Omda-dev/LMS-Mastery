<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\ChatbotSession;
use App\Models\ChatMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ChatbotApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_can_create_and_list_threads(): void
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);
        Sanctum::actingAs($user, ['*']);

        $response = $this->postJson('/api/chatbot/threads', [
            'diploma_id' => 'diploma-1',
            'group_id' => 'group-1',
            'session_name' => 'Session A',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.student_id', $user->resolveStudentProfile()->id)
            ->assertJsonPath('data.session_name', 'Session A');

        $this->getJson('/api/chatbot/threads')->assertOk()
            ->assertJsonPath('data.0.session_name', 'Session A');
    }

    public function test_student_cannot_access_other_students_thread(): void
    {
        $studentA = User::factory()->create();
        $studentA->assignRole(RoleEnum::STUDENT->value);
        $thread = ChatbotSession::query()->create([
            'student_id' => $studentA->resolveStudentProfile()->id,
            'session_id' => 'thread-123',
            'group_id' => 'group-1',
            'diploma_id' => 'diploma-1',
            'module_id' => 1,
            'session_name' => 'Private Thread',
        ]);

        $studentB = User::factory()->create();
        $studentB->assignRole(RoleEnum::STUDENT->value);
        Sanctum::actingAs($studentB, ['*']);

        $this->getJson('/api/chatbot/threads/'.$thread->session_id)
            ->assertForbidden();
    }

    public function test_student_can_store_message_and_follow_up_in_same_thread(): void
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);
        Sanctum::actingAs($user, ['*']);

        $thread = $this->postJson('/api/chatbot/threads', [
            'diploma_id' => 'diploma-1',
            'group_id' => 'group-1',
            'session_name' => 'Follow-up',
        ])->decodeResponseJson()['data'];

        $this->postJson('/api/chatbot/threads/'.$thread['session_id'].'/messages', [
            'message' => 'What is photosynthesis?',
        ])->assertCreated();

        $this->postJson('/api/chatbot/threads/'.$thread['session_id'].'/messages', [
            'message' => 'Can you explain it in one sentence?',
        ])->assertCreated();

        $this->assertDatabaseHas('chat_messages', [
            'student_id' => $user->resolveStudentProfile()->id,
            'thread_id' => $thread['session_id'],
        ]);

        $messages = $this->getJson('/api/chatbot/threads/'.$thread['session_id'].'/messages')->decodeResponseJson()['data'];
        $this->assertGreaterThanOrEqual(2, count($messages));
        $this->assertSame('Can you explain it in one sentence?', $messages[1]['content']);
    }
}
