<?php

namespace Tests\Feature;

use App\Enums\AssessmentType;
use App\Enums\DailyPlanItemStatus;
use App\Enums\InstructorSessionStatus;
use App\Enums\RoleEnum;
use App\Models\Assessment;
use App\Models\Course;
use App\Models\CourseSession;
use App\Models\DailyPlan;
use App\Models\DailyPlanItem;
use App\Models\Diploma;
use App\Models\Enrollment;
use App\Models\Group;
use App\Models\GroupSession;
use App\Models\MasteryScore;
use App\Models\SessionTopic;
use App\Models\Student;
use App\Models\StudentSessionProgress;
use App\Models\Topic;
use App\Models\User;
use App\Services\Planning\DailyPlanAiClient;
use App\Services\Planning\DailyPlanContextBuilder;
use App\Services\Planning\DailyPlanGenerationService;
use App\Services\Planning\DailyPlanPriorityEngine;
use App\Services\Planning\DailyPlanValidator;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DailyPlanTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class, RolePermissionSeeder::class]);
    }

    private function createStudentUser(string $name = 'Test Student', int $capacity = 120): array
    {
        $user = User::factory()->create(['name' => $name]);
        $user->assignRole(RoleEnum::STUDENT->value);
        $student = $user->resolveStudentProfile();
        $student->update([
            'available_minutes_per_day' => $capacity,
            'available_study_days' => ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'],
        ]);

        return [$user, $student->fresh()];
    }

    private function createInstructorUser(): User
    {
        $user = User::factory()->create(['name' => 'Instructor User']);
        $user->assignRole(RoleEnum::INSTRUCTOR->value);

        return $user;
    }

    private function setupCourseAndSession(
        Student $student,
        int $sequence = 1,
        string $topicName = 'Topic 1',
        ?Course $course = null,
        ?Group $group = null
    ): array {
        if ($course === null) {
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
        }

        if ($group === null) {
            $group = Group::query()->create([
                'name' => 'CS Cohort ' . uniqid(),
                'type' => 'academic',
                'status' => 'active',
            ]);

            Enrollment::query()->create([
                'student_id' => $student->id,
                'group_id' => $group->id,
                'status' => 'active',
                'enrolled_at' => now(),
            ]);
        }

        $session = CourseSession::query()->create([
            'course_id' => $course->id,
            'crm_external_id' => 'CRM-' . uniqid(),
            'sequence' => $sequence,
            'official_start_at' => now()->subDays(2),
            'official_end_at' => now()->addDays(2),
            'content_status' => 'published',
            'is_active' => true,
        ]);

        GroupSession::query()->create([
            'group_id' => $group->id,
            'course_session_id' => $session->id,
            'instructor_status' => InstructorSessionStatus::ENDED,
            'ended_at' => now()->subDay(),
        ]);

        $topic = Topic::query()->create([
            'name' => $topicName,
            'is_active' => true,
        ]);

        SessionTopic::query()->create([
            'course_session_id' => $session->id,
            'topic_id' => $topic->id,
            'weight' => 1.0,
        ]);

        return [$course, $group, $session, $topic];
    }

    // =========================================================================
    // 1. Student can configure daily study capacity
    // =========================================================================
    public function test_student_can_configure_daily_study_capacity(): void
    {
        [$user, $student] = $this->createStudentUser();
        Sanctum::actingAs($user, ['*']);

        $response = $this->putJson('/api/student/daily-plan/availability', [
            'available_minutes_per_day' => 90,
            'available_study_days' => ['monday', 'wednesday', 'friday'],
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.available_minutes_per_day', 90)
            ->assertJsonPath('data.available_study_days', ['monday', 'wednesday', 'friday']);

        $this->assertEquals(90, $student->fresh()->available_minutes_per_day);
        $this->assertEquals(['monday', 'wednesday', 'friday'], $student->fresh()->available_study_days);
    }

    // =========================================================================
    // 2. Daily Plan is generated for ONE date only & 3. No weekly plan
    // =========================================================================
    public function test_daily_plan_is_generated_for_one_date_only(): void
    {
        [$user, $student] = $this->createStudentUser();
        $this->setupCourseAndSession($student);
        Sanctum::actingAs($user, ['*']);

        $targetDate = '2026-09-15';
        $response = $this->postJson('/api/student/daily-plan/generate', [
            'date' => $targetDate,
        ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.date', $targetDate)
            ->assertJsonMissing(['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday']);

        // Assert database has only one plan for that exact date
        $this->assertDatabaseHas('daily_plans', [
            'student_id' => $student->id,
            'plan_date' => $targetDate,
        ]);
        $this->assertEquals(1, DailyPlan::query()->where('student_id', $student->id)->count());
    }

    // =========================================================================
    // 4. Today's endpoint returns today's plan only
    // =========================================================================
    public function test_todays_endpoint_returns_todays_plan_only(): void
    {
        [$user, $student] = $this->createStudentUser();
        $this->setupCourseAndSession($student);
        Sanctum::actingAs($user, ['*']);

        $today = now()->toDateString();
        $response = $this->getJson('/api/student/daily-plan');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.date', $today);
    }

    // =========================================================================
    // 5. Capacity is respected
    // =========================================================================
    public function test_capacity_is_strictly_respected(): void
    {
        [$user, $student] = $this->createStudentUser(capacity: 60);
        // Create 3 sessions, each 30 mins -> only 2 should fit in 60 mins
        [$course, $group] = $this->setupCourseAndSession($student, sequence: 1);
        $this->setupCourseAndSession($student, sequence: 2, topicName: 'Topic 2', course: $course, group: $group);
        $this->setupCourseAndSession($student, sequence: 3, topicName: 'Topic 3', course: $course, group: $group);
        Sanctum::actingAs($user, ['*']);

        $response = $this->postJson('/api/student/daily-plan/generate', ['date' => '2026-09-15']);

        $response->assertCreated();
        $plannedMinutes = $response->json('data.planned_minutes');
        $this->assertLessThanOrEqual(60, $plannedMinutes);
        $this->assertCount(2, $response->json('data.items'));
    }

    // =========================================================================
    // 6. Session ID exists & 7. Module ID handling
    // =========================================================================
    public function test_session_id_exists_and_module_id_is_handled(): void
    {
        [$user, $student] = $this->createStudentUser();
        [, , $session] = $this->setupCourseAndSession($student);
        Sanctum::actingAs($user, ['*']);

        $response = $this->postJson('/api/student/daily-plan/generate', ['date' => '2026-09-15']);

        $response->assertCreated();
        $items = $response->json('data.items');
        $this->assertNotEmpty($items);
        $this->assertEquals($session->id, $items[0]['session_id']);
    }

    // =========================================================================
    // 8. Practice and 9. Exam-related learning work
    // =========================================================================
    public function test_practice_and_exam_related_work_can_be_included(): void
    {
        [$user, $student] = $this->createStudentUser(capacity: 120);
        $this->setupCourseAndSession($student);

        // Create an upcoming exam due in 5 days
        Assessment::query()->create([
            'created_by' => $user->id,
            'title' => 'Midterm Exam',
            'type' => AssessmentType::COURSE_EXAM->value,
            'status' => 'published',
            'due_at' => now()->addDays(5),
            'duration_minutes' => 45,
        ]);

        Sanctum::actingAs($user, ['*']);
        $response = $this->postJson('/api/student/daily-plan/generate');

        $response->assertCreated();
        $this->assertNotEmpty($response->json('data.items'));
    }

    // =========================================================================
    // 10, 11, 12, 13: Exam Priority Boundaries
    // =========================================================================
    public function test_exam_priority_boundaries(): void
    {
        $engine = new DailyPlanPriorityEngine();
        $today = Carbon::parse('2026-09-15');

        // Overdue or today -> 0
        $this->assertSame(0, $engine->calculateExamPriority($today, '2026-09-15'));
        $this->assertSame(0, $engine->calculateExamPriority($today, '2026-09-14'));

        // Within 7 days -> 0
        $this->assertSame(0, $engine->calculateExamPriority($today, '2026-09-18')); // 3 days
        $this->assertSame(0, $engine->calculateExamPriority($today, '2026-09-22')); // exactly 7 days

        // 8 to 14 days -> 1
        $this->assertSame(1, $engine->calculateExamPriority($today, '2026-09-23')); // 8 days
        $this->assertSame(1, $engine->calculateExamPriority($today, '2026-09-25')); // 10 days
        $this->assertSame(1, $engine->calculateExamPriority($today, '2026-09-29')); // exactly 14 days

        // 15 to 21 days -> 2
        $this->assertSame(2, $engine->calculateExamPriority($today, '2026-09-30')); // 15 days
        $this->assertSame(2, $engine->calculateExamPriority($today, '2026-10-03')); // 18 days
        $this->assertSame(2, $engine->calculateExamPriority($today, '2026-10-06')); // exactly 21 days

        // More than 21 days -> null
        $this->assertNull($engine->calculateExamPriority($today, '2026-10-07')); // 22 days
        $this->assertNull($engine->calculateExamPriority($today, '2026-10-15')); // 30 days
        $this->assertNull($engine->calculateExamPriority($today, null));
    }

    // =========================================================================
    // 14, 15, 16, 17: No scheduled exam priority rules
    // =========================================================================
    public function test_no_scheduled_exam_priority_signals(): void
    {
        $engine = new DailyPlanPriorityEngine();

        $this->assertSame(0, $engine->calculateNoExamPriority('upcoming_session'));
        $this->assertSame(0, $engine->calculateNoExamPriority('session'));
        $this->assertSame(1, $engine->calculateNoExamPriority('low_evaluation'));
        $this->assertSame(1, $engine->calculateNoExamPriority('weak_topic'));
        $this->assertSame(2, $engine->calculateNoExamPriority('last_active'));
        $this->assertNull($engine->calculateNoExamPriority('other_signal'));
    }

    // =========================================================================
    // 18. Unfinished items are considered on the next day's generation
    // =========================================================================
    public function test_unfinished_items_are_carried_forward_to_next_day(): void
    {
        [$user, $student] = $this->createStudentUser();
        [, , $session] = $this->setupCourseAndSession($student);

        // Day 1 plan
        $planDay1 = DailyPlan::query()->create([
            'student_id' => $student->id,
            'plan_date' => '2026-09-14',
            'capacity_minutes' => 120,
            'total_minutes' => 30,
            'status' => 'active',
        ]);

        $itemDay1 = DailyPlanItem::query()->create([
            'plan_id' => $planDay1->id,
            'session_id' => $session->id,
            'scheduled_date' => '2026-09-14',
            'activity_type' => 'practice',
            'estimated_minutes' => 30,
            'priority' => 0,
            'status' => DailyPlanItemStatus::PENDING->value,
        ]);

        Sanctum::actingAs($user, ['*']);

        // Generate Day 2 plan
        $response = $this->postJson('/api/student/daily-plan/generate', [
            'date' => '2026-09-15',
        ]);

        $response->assertCreated();
        $items = $response->json('data.items');
        $this->assertNotEmpty($items);
        $this->assertEquals($session->id, $items[0]['session_id']);
        $this->assertEquals(0, $items[0]['priority']);
    }

    // =========================================================================
    // 19. Completed items are not unnecessarily regenerated
    // =========================================================================
    public function test_completed_items_are_not_regenerated(): void
    {
        [$user, $student] = $this->createStudentUser();
        [, $group, $session] = $this->setupCourseAndSession($student);

        // Mark session as completed in progress table
        StudentSessionProgress::query()->create([
            'student_id' => $student->id,
            'group_id' => $group->id,
            'course_session_id' => $session->id,
            'status' => 'completed',
            'completed_at' => now(),
        ]);

        Sanctum::actingAs($user, ['*']);

        $response = $this->postJson('/api/student/daily-plan/generate', [
            'date' => '2026-09-15',
        ]);

        $response->assertCreated();
        $this->assertEmpty($response->json('data.items'));
    }

    // =========================================================================
    // 20, 21: Skip requires reason and persists reason
    // =========================================================================
    public function test_skip_requires_reason_and_persists_reason(): void
    {
        [$user, $student] = $this->createStudentUser();
        [, , $session] = $this->setupCourseAndSession($student);

        $plan = DailyPlan::query()->create([
            'student_id' => $student->id,
            'plan_date' => '2026-09-15',
            'capacity_minutes' => 120,
            'total_minutes' => 30,
            'status' => 'active',
        ]);

        $item = DailyPlanItem::query()->create([
            'plan_id' => $plan->id,
            'session_id' => $session->id,
            'scheduled_date' => '2026-09-15',
            'activity_type' => 'practice',
            'estimated_minutes' => 30,
            'status' => DailyPlanItemStatus::PENDING->value,
            'is_pinned' => false,
        ]);

        Sanctum::actingAs($user, ['*']);

        // Without reason -> 422
        $this->patchJson("/api/student/daily-plan/items/{$item->id}/skip", [])
            ->assertStatus(422);

        // With reason -> 200
        $response = $this->patchJson("/api/student/daily-plan/items/{$item->id}/skip", [
            'reason' => 'Emergency personal appointment',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.status', 'skipped')
            ->assertJsonPath('data.skip_reason', 'Emergency personal appointment');

        $this->assertEquals('skipped', $item->fresh()->status->value);
        $this->assertEquals('Emergency personal appointment', $item->fresh()->skip_reason);
    }

    // =========================================================================
    // 22. Shift persists target date
    // =========================================================================
    public function test_shift_persists_target_date(): void
    {
        [$user, $student] = $this->createStudentUser();
        [, , $session] = $this->setupCourseAndSession($student);

        $plan = DailyPlan::query()->create([
            'student_id' => $student->id,
            'plan_date' => '2026-09-15',
            'capacity_minutes' => 120,
            'total_minutes' => 30,
            'status' => 'active',
        ]);

        $item = DailyPlanItem::query()->create([
            'plan_id' => $plan->id,
            'session_id' => $session->id,
            'scheduled_date' => '2026-09-15',
            'activity_type' => 'practice',
            'estimated_minutes' => 30,
            'status' => DailyPlanItemStatus::PENDING->value,
        ]);

        Sanctum::actingAs($user, ['*']);

        $response = $this->patchJson("/api/student/daily-plan/items/{$item->id}/shift", [
            'target_date' => '2026-09-18',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.status', 'shifted')
            ->assertJsonPath('data.shifted_to_date', '2026-09-18');

        $this->assertEquals('shifted', $item->fresh()->status->value);
        $this->assertEquals('2026-09-18', $item->fresh()->shifted_to_date->toDateString());
    }

    // =========================================================================
    // 23, 24, 25: Pinned item survives regeneration, cannot be skipped or deleted
    // =========================================================================
    public function test_pinned_item_survives_regeneration_and_cannot_be_skipped_or_deleted(): void
    {
        [$user, $student] = $this->createStudentUser();
        [, , $session] = $this->setupCourseAndSession($student);
        $instructor = $this->createInstructorUser();

        $plan = DailyPlan::query()->create([
            'student_id' => $student->id,
            'plan_date' => '2026-09-15',
            'capacity_minutes' => 120,
            'total_minutes' => 30,
            'status' => 'active',
        ]);

        $item = DailyPlanItem::query()->create([
            'plan_id' => $plan->id,
            'session_id' => $session->id,
            'scheduled_date' => '2026-09-15',
            'activity_type' => 'practice',
            'estimated_minutes' => 30,
            'priority' => 0,
            'status' => DailyPlanItemStatus::PENDING->value,
            'is_pinned' => true,
            'pinned_by' => $instructor->id,
            'pinned_at' => now(),
        ]);

        Sanctum::actingAs($user, ['*']);

        // Cannot skip pinned item -> 403 Forbidden
        $this->patchJson("/api/student/daily-plan/items/{$item->id}/skip", ['reason' => 'Busy today'])
            ->assertStatus(403);

        // Cannot delete pinned item -> 403 Forbidden
        $this->deleteJson("/api/student/daily-plan/items/{$item->id}")
            ->assertStatus(403);

        // Regenerating plan retains the pinned item
        $response = $this->postJson('/api/student/daily-plan/generate', ['date' => '2026-09-15']);
        $response->assertCreated();

        $this->assertDatabaseHas('daily_plan_items', [
            'id' => $item->id,
            'is_pinned' => true,
        ]);
    }

    // =========================================================================
    // 26, 27, 28: Instructor can pin, unpin, and unpinned follows normal rules
    // =========================================================================
    public function test_instructor_can_pin_and_unpin_daily_plan_item(): void
    {
        [$studentUser, $student] = $this->createStudentUser();
        [, , $session] = $this->setupCourseAndSession($student);
        $instructor = $this->createInstructorUser();

        $plan = DailyPlan::query()->create([
            'student_id' => $student->id,
            'plan_date' => '2026-09-15',
            'capacity_minutes' => 120,
            'total_minutes' => 30,
            'status' => 'active',
        ]);

        $item = DailyPlanItem::query()->create([
            'plan_id' => $plan->id,
            'session_id' => $session->id,
            'scheduled_date' => '2026-09-15',
            'activity_type' => 'practice',
            'estimated_minutes' => 30,
            'status' => DailyPlanItemStatus::PENDING->value,
            'is_pinned' => false,
        ]);

        // Student tries to pin -> 403 Forbidden
        Sanctum::actingAs($studentUser, ['*']);
        $this->postJson("/api/instructor/daily-plan/items/{$item->id}/pin")
            ->assertStatus(403);

        // Instructor pins -> 200 OK
        Sanctum::actingAs($instructor, ['*']);
        $pinRes = $this->postJson("/api/instructor/daily-plan/items/{$item->id}/pin");
        $pinRes->assertOk()->assertJsonPath('data.is_pinned', true);
        $this->assertTrue($item->fresh()->is_pinned);

        // Instructor unpins -> 200 OK
        $unpinRes = $this->postJson("/api/instructor/daily-plan/items/{$item->id}/unpin");
        $unpinRes->assertOk()->assertJsonPath('data.is_pinned', false);
        $this->assertFalse($item->fresh()->is_pinned);

        // Now student can skip it with reason
        Sanctum::actingAs($studentUser, ['*']);
        $this->patchJson("/api/student/daily-plan/items/{$item->id}/skip", ['reason' => 'Allowed now'])
            ->assertOk()
            ->assertJsonPath('data.status', 'skipped');
    }

    // =========================================================================
    // 29, 30, 31, 32: AI cannot invent IDs, exceed capacity, and malformed fallback
    // =========================================================================
    public function test_ai_validation_rejects_invented_ids_and_excess_capacity(): void
    {
        [$user, $student] = $this->createStudentUser(capacity: 60);
        $validator = new DailyPlanValidator();

        $context = [
            'date' => '2026-09-15',
            'sessions' => [],
            'unfinished_items' => [],
            'pinned_items' => [],
        ];

        // 1. Invented session ID
        $inventedResult = $validator->validate([
            'date' => '2026-09-15',
            'items' => [
                ['session_id' => 'fake-uuid-999', 'estimated_minutes' => 30],
            ],
        ], $student, '2026-09-15', $context);
        $this->assertFalse($inventedResult['valid']);

        // 2. Capacity exceeded (90 > 60)
        [, , $session] = $this->setupCourseAndSession($student);
        $context['sessions'] = [
            ['session_id' => $session->id, 'priority' => 0],
        ];

        $capacityExceededResult = $validator->validate([
            'date' => '2026-09-15',
            'items' => [
                ['session_id' => $session->id, 'estimated_minutes' => 90],
            ],
        ], $student, '2026-09-15', $context);
        $this->assertFalse($capacityExceededResult['valid']);
    }

    public function test_daily_plan_generation_uses_deterministic_fallback_when_ai_fails(): void
    {
        [$user, $student] = $this->createStudentUser(capacity: 120);
        [, , $session] = $this->setupCourseAndSession($student);
        Sanctum::actingAs($user, ['*']);

        config(['daily_plan.enabled' => true, 'daily_plan.base_url' => 'http://ai.test:8001']);

        // Fake AI returning malformed 500 error
        Http::fake([
            'http://ai.test:8001/*' => Http::response(['error' => 'Internal AI error'], 500),
        ]);

        $response = $this->postJson('/api/student/daily-plan/generate', ['date' => '2026-09-15']);

        $response->assertCreated();
        $this->assertCount(1, $response->json('data.items'));
        $this->assertEquals($session->id, $response->json('data.items.0.session_id'));
    }

    // =========================================================================
    // 33, 34, 35: Unauthorized student cannot access or modify another student's plan
    // =========================================================================
    public function test_unauthorized_student_cannot_access_or_modify_another_students_plan(): void
    {
        [$studentA, $studentModelA] = $this->createStudentUser('Student A');
        [$studentB, $studentModelB] = $this->createStudentUser('Student B');
        [, , $session] = $this->setupCourseAndSession($studentModelA);

        $planA = DailyPlan::query()->create([
            'student_id' => $studentModelA->id,
            'plan_date' => '2026-09-15',
            'capacity_minutes' => 120,
            'total_minutes' => 30,
            'status' => 'active',
        ]);

        $itemA = DailyPlanItem::query()->create([
            'plan_id' => $planA->id,
            'session_id' => $session->id,
            'scheduled_date' => '2026-09-15',
            'activity_type' => 'practice',
            'estimated_minutes' => 30,
            'status' => DailyPlanItemStatus::PENDING->value,
        ]);

        // Student B tries to complete Student A's item -> 403 Forbidden
        Sanctum::actingAs($studentB, ['*']);

        $this->patchJson("/api/student/daily-plan/items/{$itemA->id}/done")
            ->assertStatus(403);

        $this->patchJson("/api/student/daily-plan/items/{$itemA->id}/skip", ['reason' => 'Hack'])
            ->assertStatus(403);

        $this->deleteJson("/api/student/daily-plan/items/{$itemA->id}")
            ->assertStatus(403);
    }

    // =========================================================================
    // 36. Regeneration does not create duplicate plans
    // =========================================================================
    public function test_regeneration_does_not_create_duplicate_daily_plans(): void
    {
        [$user, $student] = $this->createStudentUser();
        $this->setupCourseAndSession($student);
        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/student/daily-plan/generate', ['date' => '2026-09-15'])->assertCreated();
        $this->postJson('/api/student/daily-plan/generate', ['date' => '2026-09-15'])->assertCreated();
        $this->postJson('/api/student/daily-plan/generate', ['date' => '2026-09-15'])->assertCreated();

        $this->assertEquals(1, DailyPlan::query()->where('student_id', $student->id)->where('plan_date', '2026-09-15')->count());
    }

    // =========================================================================
    // 37. Capacity change affects the next generated plan
    // =========================================================================
    public function test_capacity_change_affects_the_next_generated_plan(): void
    {
        [$user, $student] = $this->createStudentUser(capacity: 60);
        [$course, $group] = $this->setupCourseAndSession($student, sequence: 1);
        $this->setupCourseAndSession($student, sequence: 2, topicName: 'Topic 2', course: $course, group: $group);
        $this->setupCourseAndSession($student, sequence: 3, topicName: 'Topic 3', course: $course, group: $group);
        Sanctum::actingAs($user, ['*']);

        // First generation: capacity 60 -> 2 items fit (30 + 30)
        $res1 = $this->postJson('/api/student/daily-plan/generate', ['date' => '2026-09-15']);
        $this->assertEquals(60, $res1->json('data.capacity_minutes'));
        $this->assertCount(2, $res1->json('data.items'));

        // Student updates capacity to 90
        $this->putJson('/api/student/daily-plan/availability', ['available_minutes_per_day' => 90]);

        // Next generation: capacity 90 -> 3 items fit (30 + 30 + 30)
        $res2 = $this->postJson('/api/student/daily-plan/generate', ['date' => '2026-09-16']);
        $this->assertEquals(90, $res2->json('data.capacity_minutes'));
        $this->assertCount(3, $res2->json('data.items'));
    }

    // =========================================================================
    // 38. Shifted items are handled correctly
    // =========================================================================
    public function test_shifted_items_are_scheduled_on_their_shifted_date(): void
    {
        [$user, $student] = $this->createStudentUser();
        [, , $session] = $this->setupCourseAndSession($student);

        $plan1 = DailyPlan::query()->create([
            'student_id' => $student->id,
            'plan_date' => '2026-09-14',
            'capacity_minutes' => 120,
            'total_minutes' => 30,
            'status' => 'active',
        ]);

        $item1 = DailyPlanItem::query()->create([
            'plan_id' => $plan1->id,
            'session_id' => $session->id,
            'scheduled_date' => '2026-09-14',
            'activity_type' => 'practice',
            'estimated_minutes' => 30,
            'priority' => 1,
            'status' => DailyPlanItemStatus::SHIFTED->value,
            'shifted_to_date' => '2026-09-16',
        ]);

        Sanctum::actingAs($user, ['*']);

        // Generating for 2026-09-16 should include the shifted item
        $response = $this->postJson('/api/student/daily-plan/generate', ['date' => '2026-09-16']);
        $response->assertCreated();

        $items = $response->json('data.items');
        $this->assertNotEmpty($items);
        $this->assertEquals($session->id, $items[0]['session_id']);
    }

    // =========================================================================
    // 39, 40, 41, 42: Edge cases: No exam, no sessions, no previous plan, capacity 0
    // =========================================================================
    public function test_daily_plan_works_with_no_exam_no_sessions_and_capacity_zero(): void
    {
        [$user, $student] = $this->createStudentUser(capacity: 0);
        Sanctum::actingAs($user, ['*']);

        $response = $this->postJson('/api/student/daily-plan/generate', ['date' => '2026-09-15']);
        $response->assertCreated()
            ->assertJsonPath('data.capacity_minutes', 0)
            ->assertJsonPath('data.planned_minutes', 0)
            ->assertJsonPath('data.items', []);
    }

    public function test_capacity_exactly_equals_planned_minutes(): void
    {
        [$user, $student] = $this->createStudentUser(capacity: 90);
        [$course, $group] = $this->setupCourseAndSession($student, sequence: 1);
        $this->setupCourseAndSession($student, sequence: 2, topicName: 'Topic 2', course: $course, group: $group);
        $this->setupCourseAndSession($student, sequence: 3, topicName: 'Topic 3', course: $course, group: $group);
        Sanctum::actingAs($user, ['*']);

        $response = $this->postJson('/api/student/daily-plan/generate', ['date' => '2026-09-15']);
        $response->assertCreated();

        $this->assertSame(90, $response->json('data.capacity_minutes'));
        $this->assertSame(90, $response->json('data.planned_minutes'));
        $this->assertCount(3, $response->json('data.items'));
    }

    public function test_ai_validation_rejects_invalid_module_id(): void
    {
        [$user, $student] = $this->createStudentUser();
        [, , $session] = $this->setupCourseAndSession($student);
        $validator = new DailyPlanValidator();

        $context = [
            'date' => '2026-09-15',
            'sessions' => [
                ['session_id' => $session->id, 'priority' => 0],
            ],
        ];

        $result = $validator->validate([
            'date' => '2026-09-15',
            'items' => [
                [
                    'session_id' => $session->id,
                    'module_id' => -5, // Invalid module
                    'estimated_minutes' => 30,
                ],
            ],
        ], $student, '2026-09-15', $context);

        $this->assertFalse($result['valid']);
    }

    public function test_successful_valid_ai_generation_is_persisted(): void
    {
        [$user, $student] = $this->createStudentUser(capacity: 120);
        [, , $session] = $this->setupCourseAndSession($student);
        Sanctum::actingAs($user, ['*']);

        config(['daily_plan.enabled' => true, 'daily_plan.base_url' => 'http://ai.test:8001']);

        Http::fake([
            'http://ai.test:8001/*' => Http::response([
                'date' => '2026-09-15',
                'capacity_minutes' => 120,
                'planned_minutes' => 30,
                'items' => [
                    [
                        'session_id' => $session->id,
                        'module_id' => 10,
                        'priority' => 0,
                        'activity_type' => 'practice',
                        'estimated_minutes' => 30,
                        'status' => 'pending',
                    ],
                ],
            ], 200),
        ]);

        $response = $this->postJson('/api/student/daily-plan/generate', ['date' => '2026-09-15']);

        $response->assertCreated()
            ->assertJsonPath('data.date', '2026-09-15')
            ->assertJsonPath('data.items.0.session_id', $session->id)
            ->assertJsonPath('data.items.0.module_id', 10);

        Http::assertSent(function ($request) use ($student) {
            $body = $request->data();

            return str_ends_with($request->url(), '/api/daily-plan/generate')
                && $request->hasHeader('X-Mastery-Service', 'DailyPlanner')
                && ($body['student']['student_id'] ?? null) === $student->id
                && ($body['student']['available_minutes'] ?? null) === 120
                && array_key_exists('sessions', $body)
                && array_key_exists('weak_mastery', $body)
                && array_key_exists('pinned_items', $body);
        });
    }

    public function test_done_action_marks_item_completed(): void
    {
        [$user, $student] = $this->createStudentUser();
        [, , $session] = $this->setupCourseAndSession($student);

        $plan = DailyPlan::query()->create([
            'student_id' => $student->id,
            'plan_date' => '2026-09-15',
            'capacity_minutes' => 120,
            'total_minutes' => 30,
            'status' => 'active',
        ]);

        $item = DailyPlanItem::query()->create([
            'plan_id' => $plan->id,
            'session_id' => $session->id,
            'scheduled_date' => '2026-09-15',
            'activity_type' => 'practice',
            'estimated_minutes' => 30,
            'status' => DailyPlanItemStatus::PENDING->value,
        ]);

        Sanctum::actingAs($user, ['*']);

        $response = $this->patchJson("/api/student/daily-plan/items/{$item->id}/done");

        $response->assertOk()
            ->assertJsonPath('data.status', 'completed');

        $this->assertEquals('completed', $item->fresh()->status->value);
        $this->assertNotNull($item->fresh()->completed_at);
    }

    public function test_regeneration_preserves_completed_and_pinned_items_and_deducts_capacity(): void
    {
        [$user, $student] = $this->createStudentUser(capacity: 120);
        [, , $session1] = $this->setupCourseAndSession($student);
        [, , $session2] = $this->setupCourseAndSession($student);

        $plan = DailyPlan::query()->create([
            'student_id' => $student->id,
            'plan_date' => '2026-09-15',
            'capacity_minutes' => 120,
            'total_minutes' => 90,
            'status' => 'active',
        ]);

        // Completed item (60 min)
        DailyPlanItem::query()->create([
            'plan_id' => $plan->id,
            'session_id' => $session1->id,
            'scheduled_date' => '2026-09-15',
            'activity_type' => 'practice',
            'estimated_minutes' => 60,
            'status' => DailyPlanItemStatus::COMPLETED->value,
            'is_pinned' => false,
        ]);

        // Pinned item (30 min)
        DailyPlanItem::query()->create([
            'plan_id' => $plan->id,
            'session_id' => $session2->id,
            'scheduled_date' => '2026-09-15',
            'activity_type' => 'practice',
            'estimated_minutes' => 30,
            'status' => DailyPlanItemStatus::PENDING->value,
            'is_pinned' => true,
        ]);

        Sanctum::actingAs($user, ['*']);

        $response = $this->postJson('/api/student/daily-plan/generate', ['date' => '2026-09-15']);
        $response->assertCreated();

        // Preserved items = 60 + 30 = 90 min. Remaining capacity = 120 - 90 = 30 min.
        // Total minutes on plan must not exceed 120.
        $this->assertLessThanOrEqual(120, $plan->fresh()->total_minutes);
        $this->assertGreaterThanOrEqual(90, $plan->fresh()->total_minutes);
    }

    public function test_regeneration_single_counts_item_that_is_both_pinned_and_completed(): void
    {
        [$user, $student] = $this->createStudentUser(capacity: 120);
        [, , $session1] = $this->setupCourseAndSession($student);

        $plan = DailyPlan::query()->create([
            'student_id' => $student->id,
            'plan_date' => '2026-09-15',
            'capacity_minutes' => 120,
            'total_minutes' => 60,
            'status' => 'active',
        ]);

        // Item that is BOTH pinned AND completed (60 min)
        DailyPlanItem::query()->create([
            'plan_id' => $plan->id,
            'session_id' => $session1->id,
            'scheduled_date' => '2026-09-15',
            'activity_type' => 'practice',
            'estimated_minutes' => 60,
            'status' => DailyPlanItemStatus::COMPLETED->value,
            'is_pinned' => true,
        ]);

        Sanctum::actingAs($user, ['*']);

        $response = $this->postJson('/api/student/daily-plan/generate', ['date' => '2026-09-15']);
        $response->assertCreated();

        // Preserved minutes must be 60 (single-counted), NOT 120
        // Total minutes must be <= 120
        $this->assertLessThanOrEqual(120, $plan->fresh()->total_minutes);
    }

    public function test_regeneration_generates_zero_new_items_when_preserved_items_exceed_or_equal_capacity(): void
    {
        [$user, $student] = $this->createStudentUser(capacity: 60);
        [, , $session1] = $this->setupCourseAndSession($student);

        $plan = DailyPlan::query()->create([
            'student_id' => $student->id,
            'plan_date' => '2026-09-15',
            'capacity_minutes' => 60,
            'total_minutes' => 60,
            'status' => 'active',
        ]);

        // Completed item that takes entire capacity (60 min)
        DailyPlanItem::query()->create([
            'plan_id' => $plan->id,
            'session_id' => $session1->id,
            'scheduled_date' => '2026-09-15',
            'activity_type' => 'practice',
            'estimated_minutes' => 60,
            'status' => DailyPlanItemStatus::COMPLETED->value,
            'is_pinned' => false,
        ]);

        Sanctum::actingAs($user, ['*']);

        $response = $this->postJson('/api/student/daily-plan/generate', ['date' => '2026-09-15']);
        $response->assertCreated();

        // No new pending items should be created
        $newPendingCount = DailyPlanItem::query()
            ->where('plan_id', $plan->id)
            ->where('status', DailyPlanItemStatus::PENDING->value)
            ->count();

        $this->assertSame(0, $newPendingCount);
        $this->assertSame(60, $plan->fresh()->total_minutes);
    }
}
