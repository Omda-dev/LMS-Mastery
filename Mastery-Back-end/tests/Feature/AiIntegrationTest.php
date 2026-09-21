<?php

namespace Tests\Feature;

use App\Enums\QuestionSource;
use App\Enums\QuestionStatus;
use App\Enums\RoleEnum;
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
use App\Support\AiServiceAccount;
use Database\Seeders\AiServiceUserSeeder;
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

    private function aiUser(): User
    {
        $this->seed(AiServiceUserSeeder::class);

        return AiServiceAccount::userOrFail();
    }

    public function test_guest_cannot_access_ai_endpoints(): void
    {
        $this->postJson('/api/ai/practice-exams', [])->assertUnauthorized();
        $this->postJson('/api/ai/daily-plans', [])->assertUnauthorized();
    }

    public function test_token_without_ability_is_forbidden(): void
    {
        $ai = $this->aiUser();
        Sanctum::actingAs($ai, []);

        $this->postJson('/api/ai/practice-exams', ['questions' => []])->assertForbidden();
        $this->postJson('/api/ai/daily-plans', ['student_id' => 'foo'])->assertForbidden();
    }

    public function test_ai_can_store_practice_exam_with_questions(): void
    {
        $ai = $this->aiUser();
        Sanctum::actingAs($ai, [AiServiceAccount::ABILITY_SUBMIT_PRACTICE_EXAM]);

        $payload = [
            'assessment_type' => 'Exam',
            'exam_id' => null,
            'module_ids' => ['1'],
            'session_ids' => ['1_1', '1_2', '2_1'],
            'group_aim' => 'Remediation on JavaScript Arrays and Objects',
            'title' => 'Smart Group Practice Exam',
            'questions' => [
                [
                    'id' => 'ai_q_001',
                    'question_text' => 'What does Array.prototype.map return?',
                    'type' => 'single_choice',
                    'difficulty' => 'medium',
                    'options' => ['A new array', 'The same array', 'A boolean', 'An object'],
                    'answer' => 'A new array',
                    'explanation' => 'map() creates a new array populated with the results of calling a provided function on every element.',
                    'mark' => 2,
                    'module_id' => '1',
                    'session_id' => '1_1',
                ],
                [
                    'id' => 'ai_q_002',
                    'question_text' => 'Write a function sum(a, b) that returns their sum.',
                    'type' => 'code',
                    'difficulty' => 'easy',
                    'starter_code' => 'function sum(a, b) { return a + b; }',
                    'answer' => 'function sum(a, b) { return a + b; }',
                    'explanation' => 'Simple addition.',
                    'mark' => 5,
                    'module_id' => '1',
                    'session_id' => '1_2',
                ],
            ],
        ];

        $response = $this->postJson('/api/ai/practice-exams', $payload);

        $response->assertCreated();
        $response->assertJsonPath('success', true);
        $response->assertJsonPath('data.imported_count', 2);

        $this->assertDatabaseHas('questions', [
            'ai_question_id' => 'ai_q_001',
            'content' => 'What does Array.prototype.map return?',
            'source' => QuestionSource::AI->value,
            'status' => QuestionStatus::DRAFT->value,
        ]);

        $this->assertDatabaseHas('questions', [
            'ai_question_id' => 'ai_q_002',
            'source' => QuestionSource::AI->value,
            'status' => QuestionStatus::DRAFT->value,
        ]);
    }

    public function test_ai_can_store_daily_plan_and_items(): void
    {
        $ai = $this->aiUser();
        Sanctum::actingAs($ai, [AiServiceAccount::ABILITY_SUBMIT_DAILY_PLAN]);

        $user = User::factory()->create(['name' => 'Test Student']);
        $user->assignRole(RoleEnum::STUDENT->value);
        $student = $user->resolveStudentProfile();
        $student->update([
            'available_minutes_per_day' => 180,
            'available_study_days' => ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'],
        ]);

        // Create a course and course_session with crm_external_id '1_1'
        $diploma = Diploma::query()->create([
            'crm_external_id' => 'CRM-DIP-' . uniqid(),
            'name' => 'Computer Science Diploma ' . uniqid(),
            'code' => 'DIP-' . uniqid(),
            'is_active' => true,
        ]);
        $course = Course::query()->create([
            'diploma_id' => $diploma->id,
            'crm_external_id' => 'CRM-CRS-' . uniqid(),
            'name' => 'Computer Science Course',
            'is_active' => true,
        ]);
        $session = CourseSession::query()->create([
            'course_id' => $course->id,
            'crm_external_id' => '1_1',
            'sequence' => 1,
            'official_start_at' => now()->subDays(2),
            'official_end_at' => now()->addDays(2),
            'content_status' => 'published',
            'is_active' => true,
        ]);

        $payload = [
            'student_id' => $student->id,
            'plan_date' => '2026-09-20',
            'capacity_minutes' => 180,
            'items' => [
                [
                    'session_id' => '1_1',
                    'module_id' => 1,
                    'title' => 'Core Study: Functions & Scope',
                    'activity_type' => 'study_session',
                    'estimated_minutes' => 90,
                    'priority' => 1,
                    'notes' => 'Midterm prep',
                ],
                [
                    'session_id' => $session->id, // test with real UUID
                    'module_id' => 1,
                    'title' => 'Practice Lab: Closures',
                    'activity_type' => 'practice',
                    'estimated_minutes' => 90,
                    'priority' => 2,
                    'notes' => 'Reinforcement drill',
                ],
            ],
            'priority_practice_sets' => [
                [
                    'priority' => 1,
                    'practice_title' => 'Functions Practice',
                    'questions' => [
                        [
                            'id' => 'dp_q_001',
                            'question_text' => 'What is a closure in JavaScript?',
                            'type' => 'single_choice',
                            'options' => ['A function bundled with lexical scope', 'A loop', 'A DOM element'],
                            'correct_answer' => 'A function bundled with lexical scope',
                            'explanation' => 'Closures allow inner functions to access outer scope.',
                        ],
                    ],
                ],
            ],
        ];

        $response = $this->postJson('/api/ai/daily-plans', $payload);

        $response->assertCreated();
        $response->assertJsonPath('success', true);
        $response->assertJsonPath('data.items_count', 2);
        $response->assertJsonPath('data.practice_questions_imported', 1);

        $this->assertDatabaseHas('daily_plans', [
            'student_id' => $student->id,
            'plan_date' => '2026-09-20',
            'capacity_minutes' => 180,
            'total_minutes' => 180,
        ]);

        $this->assertDatabaseHas('daily_plan_items', [
            'module_id' => 1,
            'session_id' => $session->id,
            'estimated_minutes' => 90,
            'activity_type' => 'study_session',
        ]);

        $this->assertDatabaseHas('questions', [
            'ai_question_id' => 'dp_q_001',
            'content' => 'What is a closure in JavaScript?',
            'source' => QuestionSource::AI->value,
            'status' => QuestionStatus::DRAFT->value,
        ]);
    }

    public function test_store_daily_plan_rejects_missing_or_invalid_student_id_with_422(): void
    {
        $ai = $this->aiUser();
        Sanctum::actingAs($ai, [AiServiceAccount::ABILITY_SUBMIT_DAILY_PLAN]);

        // Missing student_id
        $this->postJson('/api/ai/daily-plans', [
            'plan_date' => '2026-09-20',
            'items' => [],
        ])->assertStatus(422);

        // Invalid non-existent student_id
        $nonExistentUuid = '00000000-0000-0000-0000-000000000099';
        $this->postJson('/api/ai/daily-plans', [
            'student_id' => $nonExistentUuid,
            'plan_date' => '2026-09-20',
            'items' => [],
        ])->assertStatus(422);
    }

    public function test_store_daily_plan_rejects_unresolvable_session_id_with_422(): void
    {
        $ai = $this->aiUser();
        Sanctum::actingAs($ai, [AiServiceAccount::ABILITY_SUBMIT_DAILY_PLAN]);

        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);
        $student = $user->resolveStudentProfile();

        $response = $this->postJson('/api/ai/daily-plans', [
            'student_id' => $student->id,
            'plan_date' => '2026-09-20',
            'items' => [
                [
                    'session_id' => 'unresolvable_crm_code_999',
                    'estimated_minutes' => 30,
                    'activity_type' => 'practice',
                ],
            ],
        ]);

        $response->assertStatus(422);
        $response->assertJsonPath('success', false);
    }

    public function test_store_practice_exam_links_to_smart_group_practice_exams(): void
    {
        $ai = $this->aiUser();
        Sanctum::actingAs($ai, [AiServiceAccount::ABILITY_SUBMIT_PRACTICE_EXAM]);

        $group = MasteryGroup::query()->create([
            'name' => 'Math Smart Group',
            'type' => \App\Enums\GroupType::SMART->value,
            'status' => \App\Enums\GroupStatus::ACTIVE->value,
            'source' => 'ai',
            'created_by' => $ai->id,
        ]);

        $payload = [
            'group_id' => $group->id,
            'practice_exam_id' => 'pe_test_123',
            'group_aim' => 'Master algebra',
            'questions' => [
                [
                    'id' => 'q_pe_01',
                    'question_text' => 'What is x if 2x = 4?',
                    'type' => 'single_choice',
                    'difficulty' => 'easy',
                    'answer' => '2',
                ],
            ],
        ];

        $response = $this->postJson('/api/ai/practice-exams', $payload);
        $response->assertCreated();

        $this->assertDatabaseHas('smart_group_practice_exams', [
            'group_id' => $group->id,
            'practice_exam_id' => 'pe_test_123',
            'group_aim' => 'Master algebra',
            'status' => 'assigned',
        ]);
    }

    public function test_store_practice_exam_rejects_unresolvable_topic_id_with_422(): void
    {
        $ai = $this->aiUser();
        Sanctum::actingAs($ai, [AiServiceAccount::ABILITY_SUBMIT_PRACTICE_EXAM]);

        $payload = [
            'questions' => [
                [
                    'id' => 'q_pe_02',
                    'question_text' => 'Solve for y',
                    'type' => 'single_choice',
                    'topic_id' => '00000000-0000-0000-0000-000000000088',
                    'answer' => '5',
                ],
            ],
        ];

        $this->postJson('/api/ai/practice-exams', $payload)->assertStatus(422);
    }
}
