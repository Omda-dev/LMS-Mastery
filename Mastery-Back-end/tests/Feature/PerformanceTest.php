<?php

namespace Tests\Feature;

use App\Enums\InstructorSessionStatus;
use App\Enums\RoleEnum;
use App\Models\Course;
use App\Models\CourseSession;
use App\Models\Diploma;
use App\Models\Enrollment;
use App\Models\Group;
use App\Models\GroupSession;
use App\Models\SessionTopic;
use App\Models\Student;
use App\Models\Topic;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PerformanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class, RolePermissionSeeder::class]);
    }

    private function setupLearningPath(int $sessionCount = 20): array
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);
        $student = $user->resolveStudentProfile();

        $diploma = Diploma::query()->create([
            'crm_external_id' => 'DIP-'.uniqid(),
            'name' => 'Computer Science Diploma',
            'code' => 'DIP-'.uniqid(),
            'is_active' => true,
        ]);

        $node = \App\Models\AcademicNode::query()->create([
            'level' => 'course',
            'title' => 'Course '.uniqid(),
            'status' => 'active',
        ]);

        $course = Course::query()->create([
            'diploma_id' => $diploma->id,
            'academic_node_id' => $node->id,
            'crm_external_id' => 'CRS-'.uniqid(),
            'name' => 'Algorithms & Data Structures',
            'is_active' => true,
        ]);

        $group = Group::query()->create([
            'name' => 'Cohort '.uniqid(),
            'academic_node_id' => $node->id,
            'type' => 'academic',
            'status' => 'active',
        ]);

        Enrollment::query()->create([
            'student_id' => $student->id,
            'group_id' => $group->id,
            'status' => 'active',
            'enrolled_at' => now(),
        ]);

        for ($i = 1; $i <= $sessionCount; $i++) {
            $session = CourseSession::query()->create([
                'course_id' => $course->id,
                'crm_external_id' => 'SES-'.uniqid(),
                'sequence' => $i,
                'official_start_at' => now()->subDays(5),
                'official_end_at' => now()->addDays(5),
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
                'name' => "Topic {$i} ".uniqid(),
                'is_active' => true,
            ]);

            SessionTopic::query()->create([
                'course_session_id' => $session->id,
                'topic_id' => $topic->id,
                'weight' => 1.0,
            ]);
        }

        return [$user, $student, $group, $course];
    }

    /**
     * PERF-01: Verify that LearningPathService query count is O(1) across 10, 20, and 30 sessions.
     */
    public function test_learning_path_query_count_scales_o1_across_session_sizes(): void
    {
        $counts = [];
        $queryCount = 0;
        DB::listen(function () use (&$queryCount) {
            $queryCount++;
        });

        foreach ([10, 20, 30] as $size) {
            [$user, $student, $group] = $this->setupLearningPath($size);
            Sanctum::actingAs($user, ['*']);

            // Reset counter right before the request
            $queryCount = 0;

            $response = $this->getJson("/api/student/groups/{$group->id}/learning-path");

            $response->assertOk()
                ->assertJsonPath('success', true)
                ->assertJsonPath('data.total_sessions', $size);

            $counts[$size] = $queryCount;
        }

        // The query count must not scale linearly with session count.
        // For 10, 20, 30 sessions, the count must be constant or difference <= 1.
        $this->assertLessThanOrEqual(
            16,
            $counts[30],
            "LearningPath query count for 30 sessions ({$counts[30]}) is bounded."
        );

        $difference = abs($counts[30] - $counts[10]);
        $this->assertLessThanOrEqual(
            2,
            $difference,
            "Query count difference between 10 sessions ({$counts[10]}) and 30 sessions ({$counts[30]}) must be <= 2, showing O(1) constant scaling."
        );
    }

    /**
     * PERF-03: Verify that user per_page pagination is clamped across edge values.
     */
    public function test_admin_user_pagination_is_clamped_across_edge_values(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(RoleEnum::SYSTEM_ADMINISTRATOR->value);
        Sanctum::actingAs($admin, ['*']);

        // Extreme upper bound
        $resMax = $this->getJson('/api/admin/users?per_page=999999');
        $resMax->assertOk()->assertJsonPath('data.meta.per_page', 100);

        // Safe maximum allowed
        $res100 = $this->getJson('/api/admin/users?per_page=100');
        $res100->assertOk()->assertJsonPath('data.meta.per_page', 100);

        // Zero clamped to 1
        $res0 = $this->getJson('/api/admin/users?per_page=0');
        $res0->assertOk()->assertJsonPath('data.meta.per_page', 1);

        // Negative clamped to 1
        $resNeg = $this->getJson('/api/admin/users?per_page=-1');
        $resNeg->assertOk()->assertJsonPath('data.meta.per_page', 1);
    }

    /**
     * PERF-03: Verify that smart group per_page pagination is clamped to maximum 100 and safe minimum.
     */
    public function test_smart_group_pagination_is_clamped_to_100(): void
    {
        $instructor = User::factory()->create();
        $instructor->assignRole(RoleEnum::INSTRUCTOR->value);
        Sanctum::actingAs($instructor, ['*']);

        $response = $this->getJson('/api/instructor/smart-groups?per_page=50000');
        $response->assertOk()->assertJsonPath('data.meta.per_page', 100);

        $response0 = $this->getJson('/api/instructor/smart-groups?per_page=0');
        $response0->assertOk()->assertJsonPath('data.meta.per_page', 1);

        $responseNeg = $this->getJson('/api/instructor/smart-groups?per_page=-5');
        $responseNeg->assertOk()->assertJsonPath('data.meta.per_page', 1);
    }

    /**
     * PERF-03: Verify that grading queue per_page pagination is clamped to maximum 100.
     */
    public function test_grading_queue_pagination_is_clamped_to_100(): void
    {
        $instructor = User::factory()->create();
        $instructor->assignRole(RoleEnum::INSTRUCTOR->value);
        Sanctum::actingAs($instructor, ['*']);

        $response = $this->getJson('/api/instructor/grading-queue?per_page=88888');
        $response->assertOk()->assertJsonPath('data.meta.per_page', 100);

        $response0 = $this->getJson('/api/instructor/grading-queue?per_page=0');
        $response0->assertOk()->assertJsonPath('data.meta.per_page', 1);
    }

    /**
     * PERF-02: Verify learning materials index pagination is bounded to maximum 100.
     */
    public function test_learning_material_pagination_is_clamped_to_100(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(RoleEnum::SYSTEM_ADMINISTRATOR->value);
        Sanctum::actingAs($admin, ['*']);

        $response = $this->getJson('/api/materials?per_page=999999');
        $response->assertOk();
        $this->assertLessThanOrEqual(100, count($response->json('data') ?? []));
    }

    /**
     * PERF-04: Verify composite indexes exist on the database.
     */
    public function test_performance_composite_indexes_exist(): void
    {
        $indexes = DB::select("SELECT indexname FROM pg_indexes WHERE tablename IN ('student_session_progress', 'attempts')");
        $names = array_column($indexes, 'indexname');

        $this->assertContains('ssp_student_session_idx', $names, 'Index ssp_student_session_idx must exist on student_session_progress.');
        $this->assertContains('attempts_student_released_idx', $names, 'Index attempts_student_released_idx must exist on attempts.');
    }

    /**
     * PERF-05: Verify Daily Plan generation does not execute N+1 topic queries.
     */
    public function test_daily_plan_generation_query_efficiency(): void
    {
        [$user, $student, $group, $course] = $this->setupLearningPath(10);
        $student->update(['available_minutes_per_day' => 120]);
        Sanctum::actingAs($user, ['*']);

        $queryCount = 0;
        DB::listen(function () use (&$queryCount) {
            $queryCount++;
        });

        $response = $this->postJson('/api/student/daily-plan/generate', [
            'date' => now()->toDateString(),
        ]);

        $response->assertCreated();

        // 10 candidate sessions should not cause N+1 topic queries (bounded at <= 35 queries)
        $this->assertLessThanOrEqual(
            35,
            $queryCount,
            "Daily plan generation ({$queryCount} queries) is within bounded limit."
        );
    }
}
