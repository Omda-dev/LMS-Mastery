<?php

namespace Tests\Feature;

use App\Enums\QuestionSource;
use App\Enums\QuestionStatus;
use App\Enums\RoleEnum;
use App\Models\AcademicNode;
use App\Models\AcademicScopeAssignment;
use App\Models\Course;
use App\Models\CourseSession;
use App\Models\DailyPlan;
use App\Models\DailyPlanItem;
use App\Models\Diploma;
use App\Models\MasteryGroup;
use App\Models\Question;
use App\Models\SmartGroupPracticeExam;
use App\Models\Student;
use App\Models\Topic;
use App\Models\User;
use App\Services\AI\SmartGroupAiClient;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AiIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class, RolePermissionSeeder::class]);
    }

    private function createInstructor(): User
    {
        $user = User::factory()->create(['name' => 'Dr. Instructor']);
        $user->assignRole(RoleEnum::INSTRUCTOR->value);

        return $user;
    }

    private function createStudent(): array
    {
        $user = User::factory()->create(['name' => 'John Student']);
        $user->assignRole(RoleEnum::STUDENT->value);
        $student = $user->resolveStudentProfile();
        $student->update([
            'available_minutes_per_day' => 180,
            'available_study_days' => ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'],
        ]);

        return [$user, $student];
    }

    public function test_legacy_ai_callback_routes_are_decommissioned(): void
    {
        $this->postJson('/api/ai/practice-exams', [])->assertNotFound();
        $this->postJson('/api/ai/daily-plans', [])->assertNotFound();
        $this->postJson('/api/ai/smart-groups', [])->assertNotFound();
    }

    public function test_guest_cannot_access_ai_generation_endpoints(): void
    {
        $this->postJson('/api/instructor/smart-groups/generate-ai', [])
            ->assertUnauthorized();

        $this->postJson('/api/student/daily-plan/generate', [])
            ->assertUnauthorized();
    }

    public function test_student_cannot_access_instructor_smart_group_ai_endpoint(): void
    {
        [$studentUser] = $this->createStudent();
        Sanctum::actingAs($studentUser);

        $this->postJson('/api/instructor/smart-groups/generate-ai', [
            'topic_id' => (string) \Illuminate\Support\Str::uuid(),
        ])->assertForbidden();
    }

    public function test_invalid_smart_group_payload_returns_422(): void
    {
        $instructor = $this->createInstructor();
        Sanctum::actingAs($instructor);

        // Missing required topic_id
        $this->postJson('/api/instructor/smart-groups/generate-ai', [
            'group_aim' => 'Algebra review',
        ])->assertStatus(422);

        // Non-existent topic_id
        $this->postJson('/api/instructor/smart-groups/generate-ai', [
            'topic_id' => '00000000-0000-0000-0000-000000000099',
        ])->assertStatus(422);
    }

    public function test_instructor_cannot_generate_smart_group_for_out_of_scope_topic(): void
    {
        $instructor = $this->createInstructor();
        Sanctum::actingAs($instructor);

        // Create two diplomas
        $diplomaNode1 = AcademicNode::query()->create([
            'title' => 'Assigned Diploma',
            'level' => 1,
            'status' => 'active',
        ]);
        $diplomaNode2 = AcademicNode::query()->create([
            'title' => 'Unassigned Diploma',
            'level' => 1,
            'status' => 'active',
        ]);

        // Assign instructor to diploma 1 only
        AcademicScopeAssignment::query()->create([
            'user_id' => $instructor->id,
            'diploma_node_id' => $diplomaNode1->id,
        ]);

        // Create topic in diploma 2
        $outOfScopeTopic = Topic::query()->create([
            'name' => 'Advanced Robotics',
            'diploma_node_id' => $diplomaNode2->id,
            'is_active' => true,
        ]);

        $response = $this->postJson('/api/instructor/smart-groups/generate-ai', [
            'topic_id' => $outOfScopeTopic->id,
        ]);

        $response->assertForbidden();
        $response->assertJsonPath('message', 'The selected topic is outside your assigned academic scope.');
    }

    public function test_instructor_can_generate_smart_group_via_laravel_mediated_flow(): void
    {
        $instructor = $this->createInstructor();
        Sanctum::actingAs($instructor);

        $topic = Topic::query()->create([
            'name' => 'Functions & Closures',
            'is_active' => true,
        ]);

        // Mock SmartGroupAiClient to simulate successful FastAPI calculation
        $mockClient = $this->createMock(SmartGroupAiClient::class);
        $mockClient->expects($this->once())
            ->method('generatePracticeExam')
            ->willReturn([
                'status' => 'success',
                'practice_exam_id' => 'pe_exam_mock_001',
                'group_aim' => 'Master functions and closures',
                'questions' => [
                    [
                        'id' => 'mock_q_01',
                        'question_text' => 'What is lexical scoping in JavaScript?',
                        'type' => 'single_choice',
                        'difficulty' => 'medium',
                        'options' => ['Scope determined by position in code', 'Dynamic runtime scope', 'Global only'],
                        'correct_answer' => 'Scope determined by position in code',
                        'explanation' => 'Lexical scope is based on physical nesting.',
                        'mark' => 2,
                    ],
                ],
            ]);

        $this->app->instance(SmartGroupAiClient::class, $mockClient);

        $payload = [
            'topic_id' => $topic->id,
            'name' => 'Functions Mastery Cohort',
            'group_aim' => 'Master functions and closures',
        ];

        $response = $this->postJson('/api/instructor/smart-groups/generate-ai', $payload);

        $response->assertCreated();
        $response->assertJsonPath('success', true);
        $response->assertJsonPath('data.name', 'Functions Mastery Cohort');

        // Verify database persistence: created_by MUST be the human instructor!
        $this->assertDatabaseHas('mastery_groups', [
            'name' => 'Functions Mastery Cohort',
            'source' => 'ai',
            'created_by' => $instructor->id,
            'focus_topic_id' => $topic->id,
            'status' => 'pending_approval',
        ]);

        $this->assertDatabaseHas('questions', [
            'ai_question_id' => 'mock_q_01',
            'content' => 'What is lexical scoping in JavaScript?',
            'source' => QuestionSource::AI->value,
            'status' => QuestionStatus::DRAFT->value,
            'created_by' => $instructor->id,
        ]);

        $group = MasteryGroup::query()->where('name', 'Functions Mastery Cohort')->first();
        $this->assertNotNull($group);

        $this->assertDatabaseHas('smart_group_practice_exams', [
            'group_id' => $group->id,
            'practice_exam_id' => 'pe_exam_mock_001',
            'status' => 'assigned',
        ]);
    }

    public function test_student_can_generate_daily_plan_via_canonical_endpoint(): void
    {
        [$studentUser, $student] = $this->createStudent();
        Sanctum::actingAs($studentUser);

        $response = $this->postJson('/api/student/daily-plan/generate', [
            'date' => '2026-09-22',
        ]);

        $response->assertCreated();
        $response->assertJsonPath('success', true);

        // Verify database persistence under student ID
        $this->assertDatabaseHas('daily_plans', [
            'student_id' => $student->id,
            'plan_date' => '2026-09-22',
        ]);
    }
}
