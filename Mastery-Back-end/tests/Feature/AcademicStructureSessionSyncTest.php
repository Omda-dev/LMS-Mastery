<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\AcademicNode;
use App\Models\Course;
use App\Models\CourseSession;
use App\Models\Group;
use App\Models\InstructorScope;
use App\Models\User;
use App\Services\LearningPathService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AcademicStructureSessionSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class, RolePermissionSeeder::class]);
    }

    public function test_creating_diploma_structure_automatically_syncs_courses_and_sessions(): void
    {
        $administrator = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        Sanctum::actingAs($administrator, ['*']);

        $response = $this->postJson('/api/academic/structure', [
            'name' => 'Data Engineering',
            'sessions' => [
                ['title' => 'Session 1 Intro'],
                ['title' => 'Session 2 Pipelines'],
                ['title' => 'Session 3 Warehousing'],
                ['title' => 'Session 4 Orchestration'],
            ],
        ]);

        $response->assertCreated();

        $diplomaNode = AcademicNode::query()->where('title', 'Data Engineering')->first();
        $this->assertNotNull($diplomaNode);

        // Assert operational course was created and linked to the node
        $course = Course::query()->where('academic_node_id', $diplomaNode->id)->first();
        $this->assertNotNull($course);
        $this->assertSame('Data Engineering', $course->name);

        // Assert 4 operational course sessions were created
        $sessions = CourseSession::query()->where('course_id', $course->id)->orderBy('sequence')->get();
        $this->assertCount(4, $sessions);
        $this->assertSame([1, 2, 3, 4], $sessions->pluck('sequence')->all());
    }

    public function test_instructor_session_release_returns_synced_sessions_without_seeder(): void
    {
        $administrator = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        Sanctum::actingAs($administrator, ['*']);

        // 1. Create diploma with 5 sessions
        $response = $this->postJson('/api/academic/structure', [
            'name' => 'Cyber Security',
            'sessions' => [
                ['title' => 'Session 1'],
                ['title' => 'Session 2'],
                ['title' => 'Session 3'],
                ['title' => 'Session 4'],
                ['title' => 'Session 5'],
            ],
        ]);
        $response->assertCreated();

        $diplomaNode = AcademicNode::query()->where('title', 'Cyber Security')->first();
        $course = Course::query()->where('academic_node_id', $diplomaNode->id)->first();

        // 2. Set up group linked to this diploma node and an instructor
        $instructor = $this->userWithRole(RoleEnum::INSTRUCTOR);
        $group = Group::query()->create([
            'academic_node_id' => $diplomaNode->id,
            'course_id' => $course->id,
            'name' => 'Cyber-G1',
            'status' => 'active',
        ]);

        \App\Models\AcademicScopeAssignment::query()->create([
            'user_id' => $instructor->id,
            'group_id' => $group->id,
            'diploma_node_id' => $diplomaNode->id,
        ]);

        // 3. Instructor accesses session releases
        Sanctum::actingAs($instructor, ['*']);
        $sessionsResponse = $this->getJson("/api/instructor/groups/{$group->id}/sessions");

        $sessionsResponse->assertOk();
        $sessionsData = $sessionsResponse->json('data.sessions');
        $this->assertCount(5, $sessionsData);
        $this->assertSame([1, 2, 3, 4, 5], collect($sessionsData)->pluck('sequence')->all());

        // 4. Update the diploma by adding 2 new sessions
        Sanctum::actingAs($administrator, ['*']);
        $updateResponse = $this->patchJson("/api/academic/structure/{$diplomaNode->id}", [
            'sessions' => [
                ['title' => 'Session 6 Advanced'],
                ['title' => 'Session 7 Mastery'],
            ],
        ]);
        $updateResponse->assertOk();

        // 5. Instructor accesses session releases again and sees 7 sessions
        Sanctum::actingAs($instructor, ['*']);
        $updatedSessionsResponse = $this->getJson("/api/instructor/groups/{$group->id}/sessions");
        $updatedSessionsResponse->assertOk();
        $updatedSessionsData = $updatedSessionsResponse->json('data.sessions');
        $this->assertCount(7, $updatedSessionsData);
        $this->assertSame([1, 2, 3, 4, 5, 6, 7], collect($updatedSessionsData)->pluck('sequence')->all());
    }

    public function test_on_demand_sync_heals_groups_with_missing_course_sessions(): void
    {
        // 1. Manually create Academic Node structure without operational course sessions
        $diplomaNode = AcademicNode::query()->create([
            'title' => 'Cloud Computing',
            'level' => 'diploma',
            'status' => 'active',
        ]);

        for ($i = 1; $i <= 4; $i++) {
            $diplomaNode->children()->create([
                'title' => "Cloud Session {$i}",
                'level' => 'session',
                'status' => 'active',
            ]);
        }

        $group = Group::query()->create([
            'academic_node_id' => $diplomaNode->id,
            'name' => 'Cloud-G1',
            'status' => 'active',
        ]);

        // Verify that before calling getCourseSessions, no course sessions exist for Cloud Computing
        $this->assertDatabaseMissing('courses', ['name' => 'Cloud Computing']);

        // 2. Resolve sessions via LearningPathService
        /** @var LearningPathService $service */
        $service = app(LearningPathService::class);
        $sessions = $service->getCourseSessions($group);

        // 3. Assert on-demand self-healing synced the sessions
        $this->assertCount(4, $sessions);
        $this->assertSame([1, 2, 3, 4], $sessions->pluck('sequence')->all());
        $this->assertDatabaseHas('courses', ['academic_node_id' => $diplomaNode->id, 'name' => 'Cloud Computing']);
    }

    private function userWithRole(RoleEnum $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role->value);

        return $user;
    }
}
