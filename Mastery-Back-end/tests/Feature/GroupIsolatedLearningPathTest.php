<?php

namespace Tests\Feature;

use App\Enums\AssessmentStatus;
use App\Enums\AssessmentType;
use App\Enums\InstructorSessionStatus;
use App\Enums\RoleEnum;
use App\Enums\StudentSessionStatus;
use App\Models\Assessment;
use App\Models\Attempt;
use App\Models\Course;
use App\Models\CourseSession;
use App\Models\Group;
use App\Models\GroupSession;
use App\Models\LearningCheckpoint;
use App\Models\Playlist;
use App\Models\PlaylistItem;
use App\Models\Student;
use App\Models\StudentSessionProgress;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GroupIsolatedLearningPathTest extends TestCase
{
    use RefreshDatabase;

    private User $instructorA;
    private User $instructorB;
    private Group $group1;
    private Group $group2;
    private Group $group3;
    private Course $course;
    private CourseSession $session1;
    private CourseSession $session2;
    private CourseSession $session3;
    private CourseSession $session4;
    private CourseSession $session5;
    private CourseSession $session6;
    private Student $studentA1;
    private Student $studentA2;
    private Student $studentB1;

    protected function setUp(): void
    {
        parent::setUp();

        // Mock Chatbot client
        $mockChatbot = $this->createMock(\App\Contracts\Chatbot\ChatbotClientInterface::class);
        $mockChatbot->method('isAvailable')->willReturn(true);
        $mockChatbot->method('chat')->willReturn([
            'answer' => 'Session 1 covers introductory concepts.',
            'citations' => [],
            'refused' => false,
        ]);
        $this->app->instance(\App\Contracts\Chatbot\ChatbotClientInterface::class, $mockChatbot);

        // Create Instructors
        $this->instructorA = User::factory()->create();
        $this->instructorA->assignRole(RoleEnum::INSTRUCTOR->value);

        $this->instructorB = User::factory()->create();
        $this->instructorB->assignRole(RoleEnum::INSTRUCTOR->value);

        // Create AcademicNode, Diploma and Course
        $academicNode = \App\Models\AcademicNode::query()->create([
            'title' => 'Web Development Diploma Node',
            'level' => 'diploma',
            'status' => 'active',
        ]);

        $diploma = \App\Models\Diploma::query()->create([
            'code' => 'web-dev',
            'name' => 'Web Dev Diploma',
            'crm_external_id' => 'dip-1',
        ]);

        $this->course = Course::query()->create([
            'diploma_id' => $diploma->id,
            'academic_node_id' => $academicNode->id,
            'name' => 'Web Development Diploma',
            'is_active' => true,
            'crm_external_id' => 'course-1',
        ]);

        $this->session1 = CourseSession::query()->create(['course_id' => $this->course->id, 'crm_external_id' => 'cs-1', 'sequence' => 1, 'official_start_at' => now(), 'official_end_at' => now()->addHour()]);
        $this->session2 = CourseSession::query()->create(['course_id' => $this->course->id, 'crm_external_id' => 'cs-2', 'sequence' => 2, 'official_start_at' => now(), 'official_end_at' => now()->addHour()]);
        $this->session3 = CourseSession::query()->create(['course_id' => $this->course->id, 'crm_external_id' => 'cs-3', 'sequence' => 3, 'official_start_at' => now(), 'official_end_at' => now()->addHour()]);
        $this->session4 = CourseSession::query()->create(['course_id' => $this->course->id, 'crm_external_id' => 'cs-4', 'sequence' => 4, 'official_start_at' => now(), 'official_end_at' => now()->addHour()]);
        $this->session5 = CourseSession::query()->create(['course_id' => $this->course->id, 'crm_external_id' => 'cs-5', 'sequence' => 5, 'official_start_at' => now(), 'official_end_at' => now()->addHour()]);
        $this->session6 = CourseSession::query()->create(['course_id' => $this->course->id, 'crm_external_id' => 'cs-6', 'sequence' => 6, 'official_start_at' => now(), 'official_end_at' => now()->addHour()]);

        // Create Groups
        $this->group1 = Group::query()->create(['name' => 'Group 1', 'academic_node_id' => $academicNode->id, 'status' => 'active']);
        $this->group2 = Group::query()->create(['name' => 'Group 2', 'academic_node_id' => $academicNode->id, 'status' => 'active']);
        $this->group3 = Group::query()->create(['name' => 'Group 3', 'academic_node_id' => $academicNode->id, 'status' => 'active']);

        // Assign Instructor A to Group 1 and Group 2, Instructor B to Group 3
        $this->instructorA->academicScopeAssignments()->create(['diploma_node_id' => $academicNode->id, 'group_id' => $this->group1->id]);
        $this->instructorA->academicScopeAssignments()->create(['diploma_node_id' => $academicNode->id, 'group_id' => $this->group2->id]);
        $this->instructorB->academicScopeAssignments()->create(['diploma_node_id' => $academicNode->id, 'group_id' => $this->group3->id]);

        // Create Students and Enrollments
        $userStudentA1 = User::factory()->create();
        $userStudentA1->assignRole(RoleEnum::STUDENT->value);
        $this->studentA1 = $userStudentA1->resolveStudentProfile();
        $this->studentA1->groups()->attach($this->group1->id, ['id' => (string) str()->uuid(), 'status' => 'active', 'enrolled_at' => now()]);

        $userStudentA2 = User::factory()->create();
        $userStudentA2->assignRole(RoleEnum::STUDENT->value);
        $this->studentA2 = $userStudentA2->resolveStudentProfile();
        $this->studentA2->groups()->attach($this->group1->id, ['id' => (string) str()->uuid(), 'status' => 'active', 'enrolled_at' => now()]);

        $userStudentB1 = User::factory()->create();
        $userStudentB1->assignRole(RoleEnum::STUDENT->value);
        $this->studentB1 = $userStudentB1->resolveStudentProfile();
        $this->studentB1->groups()->attach($this->group2->id, ['id' => (string) str()->uuid(), 'status' => 'active', 'enrolled_at' => now()]);

        // Map video playlist items to sessions
        $playlist = Playlist::query()->create(['title' => 'Web Dev Playlist', 'provider' => 'youtube']);
        PlaylistItem::query()->create([
            'playlist_id' => $playlist->id,
            'course_session_id' => $this->session1->id,
            'title' => 'Session 1 Intro Video',
            'video_id' => 'v1111',
            'url' => 'https://youtube.com/watch?v=v1111',
            'duration_seconds' => 600,
            'sequence' => 1,
        ]);
        PlaylistItem::query()->create([
            'playlist_id' => $playlist->id,
            'course_session_id' => $this->session2->id,
            'title' => 'Session 2 Deep Dive Video',
            'video_id' => 'v2222',
            'url' => 'https://youtube.com/watch?v=v2222',
            'duration_seconds' => 1200,
            'sequence' => 2,
        ]);
    }

    public function test_instructor_can_have_multiple_groups_with_isolated_session_release_states(): void
    {
        // Instructor A ends Session 1 for Group 1
        $response1 = $this->actingAs($this->instructorA, 'sanctum')
            ->postJson("/api/instructor/groups/{$this->group1->id}/sessions/{$this->session1->id}/end");

        $response1->assertStatus(200);
        $response1->assertJsonPath('data.instructor_status', 'ended');

        // Check Group 1 release state
        $this->assertDatabaseHas('group_sessions', [
            'group_id' => $this->group1->id,
            'course_session_id' => $this->session1->id,
            'instructor_status' => 'ended',
        ]);

        // Group 2 and Group 3 must NOT be modified
        $this->assertDatabaseMissing('group_sessions', [
            'group_id' => $this->group2->id,
            'course_session_id' => $this->session1->id,
        ]);
        $this->assertDatabaseMissing('group_sessions', [
            'group_id' => $this->group3->id,
            'course_session_id' => $this->session1->id,
        ]);

        // Instructor A ends Session 5 for Group 2
        $response2 = $this->actingAs($this->instructorA, 'sanctum')
            ->postJson("/api/instructor/groups/{$this->group2->id}/sessions/{$this->session5->id}/end");

        $response2->assertStatus(200);
        $this->assertDatabaseHas('group_sessions', [
            'group_id' => $this->group2->id,
            'course_session_id' => $this->session5->id,
            'instructor_status' => 'ended',
        ]);

        // Group 1 Session 5 remains not started/unreleased
        $this->assertDatabaseMissing('group_sessions', [
            'group_id' => $this->group1->id,
            'course_session_id' => $this->session5->id,
        ]);
    }

    public function test_end_session_action_is_idempotent(): void
    {
        $this->actingAs($this->instructorA, 'sanctum')
            ->postJson("/api/instructor/groups/{$this->group1->id}/sessions/{$this->session1->id}/end")
            ->assertStatus(200);

        // Second call should return 200 without creating duplicate records or erroring
        $this->actingAs($this->instructorA, 'sanctum')
            ->postJson("/api/instructor/groups/{$this->group1->id}/sessions/{$this->session1->id}/end")
            ->assertStatus(200);

        $this->assertEquals(1, GroupSession::query()->where('group_id', $this->group1->id)->where('course_session_id', $this->session1->id)->count());
    }

    public function test_end_session_does_not_mass_create_student_progress(): void
    {
        $this->actingAs($this->instructorA, 'sanctum')
            ->postJson("/api/instructor/groups/{$this->group1->id}/sessions/{$this->session1->id}/end")
            ->assertStatus(200);

        // No StudentSessionProgress records should be mass created
        $this->assertEquals(0, StudentSessionProgress::query()->count());
    }

    public function test_instructor_cannot_end_session_for_another_instructors_group(): void
    {
        // Instructor A tries to end session for Group 3 (owned by Instructor B)
        $this->actingAs($this->instructorA, 'sanctum')
            ->postJson("/api/instructor/groups/{$this->group3->id}/sessions/{$this->session1->id}/end")
            ->assertStatus(403);
    }

    public function test_student_in_group_can_access_released_session_and_is_blocked_from_unreleased_session(): void
    {
        // Release Session 1 for Group 1
        $this->actingAs($this->instructorA, 'sanctum')
            ->postJson("/api/instructor/groups/{$this->group1->id}/sessions/{$this->session1->id}/end");

        // Student A1 requests learning path
        $response = $this->actingAs($this->studentA1->user, 'sanctum')
            ->getJson("/api/student/groups/{$this->group1->id}/learning-path");

        $response->assertStatus(200);
        $response->assertJsonPath('data.sessions.0.id', $this->session1->id);
        $response->assertJsonPath('data.sessions.0.availability', 'available');
        $response->assertJsonPath('data.sessions.0.video.video_id', 'v1111');

        $response->assertJsonPath('data.sessions.1.id', $this->session2->id);
        $response->assertJsonPath('data.sessions.1.availability', 'locked');
        $response->assertJsonPath('data.sessions.1.video', null);

        // Student A1 requests session 1 details -> allowed
        $this->actingAs($this->studentA1->user, 'sanctum')
            ->getJson("/api/student/groups/{$this->group1->id}/sessions/{$this->session1->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.video.video_id', 'v1111');

        // Student A1 requests session 2 details -> forbidden (403)
        $this->actingAs($this->studentA1->user, 'sanctum')
            ->getJson("/api/student/groups/{$this->group1->id}/sessions/{$this->session2->id}")
            ->assertStatus(403);
    }

    public function test_locked_session_video_cannot_be_retrieved_via_direct_api_request(): void
    {
        // Release Session 1, leave Session 2 locked
        $this->actingAs($this->instructorA, 'sanctum')
            ->postJson("/api/instructor/groups/{$this->group1->id}/sessions/{$this->session1->id}/end");

        // Direct request for Session 1 video -> 200 OK
        $this->actingAs($this->studentA1->user, 'sanctum')
            ->getJson("/api/student/groups/{$this->group1->id}/sessions/{$this->session1->id}/video")
            ->assertStatus(200)
            ->assertJsonPath('data.video_id', 'v1111');

        // Direct request for Session 2 video (LOCKED) -> 403 Forbidden
        $this->actingAs($this->studentA1->user, 'sanctum')
            ->getJson("/api/student/groups/{$this->group1->id}/sessions/{$this->session2->id}/video")
            ->assertStatus(403);
    }

    public function test_student_from_another_group_cannot_access_unreleased_content_via_parameter_tampering(): void
    {
        // Release Session 1 for Group 1 only
        $this->actingAs($this->instructorA, 'sanctum')
            ->postJson("/api/instructor/groups/{$this->group1->id}/sessions/{$this->session1->id}/end");

        // Student B1 (in Group 2) tries to request Group 1's learning path -> 403 Forbidden
        $this->actingAs($this->studentB1->user, 'sanctum')
            ->getJson("/api/student/groups/{$this->group1->id}/learning-path")
            ->assertStatus(403);

        // Student B1 tries to request Session 1 under Group 2 (where it is NOT released) -> 403 Forbidden
        $this->actingAs($this->studentB1->user, 'sanctum')
            ->getJson("/api/student/groups/{$this->group2->id}/sessions/{$this->session1->id}/video")
            ->assertStatus(403);
    }

    public function test_student_progress_is_tracked_independently(): void
    {
        // Release Session 1
        $this->actingAs($this->instructorA, 'sanctum')
            ->postJson("/api/instructor/groups/{$this->group1->id}/sessions/{$this->session1->id}/end");

        // Student A1 completes Session 1
        $this->actingAs($this->studentA1->user, 'sanctum')
            ->postJson("/api/student/groups/{$this->group1->id}/sessions/{$this->session1->id}/complete")
            ->assertStatus(200);

        // Verify Student A1 has progress status COMPLETED
        $this->assertDatabaseHas('student_session_progress', [
            'student_id' => $this->studentA1->id,
            'group_id' => $this->group1->id,
            'course_session_id' => $this->session1->id,
            'status' => 'completed',
        ]);

        // Student A2 in the same group has NOT completed it yet
        $this->assertDatabaseMissing('student_session_progress', [
            'student_id' => $this->studentA2->id,
            'group_id' => $this->group1->id,
            'course_session_id' => $this->session1->id,
            'status' => 'completed',
        ]);
    }

    public function test_quiz_checkpoint_blocks_next_session_until_passed(): void
    {
        // Create an Assessment
        $assessment = Assessment::query()->create([
            'created_by' => $this->instructorA->id,
            'title' => 'Checkpoint 1 Quiz',
            'type' => AssessmentType::SESSION_QUIZ->value,
            'status' => AssessmentStatus::PUBLISHED->value,
            'is_graded' => true,
        ]);

        // Create a checkpoint after Session 1 that unlocks Session 2
        LearningCheckpoint::query()->create([
            'course_id' => $this->course->id,
            'trigger_session_id' => $this->session1->id,
            'unlocks_session_id' => $this->session2->id,
            'assessment_id' => $assessment->id,
            'is_required' => true,
            'pass_percentage' => 70.00,
        ]);

        // Release Session 1 AND Session 2 for Group 1
        $this->actingAs($this->instructorA, 'sanctum')
            ->postJson("/api/instructor/groups/{$this->group1->id}/sessions/{$this->session1->id}/end");
        $this->actingAs($this->instructorA, 'sanctum')
            ->postJson("/api/instructor/groups/{$this->group1->id}/sessions/{$this->session2->id}/end");

        // Even though Session 2 is released by Instructor, Student A1 has NOT passed Checkpoint 1 yet -> Session 2 remains locked!
        $this->actingAs($this->studentA1->user, 'sanctum')
            ->getJson("/api/student/groups/{$this->group1->id}/sessions/{$this->session2->id}")
            ->assertStatus(403);

        $form = \App\Models\AssessmentForm::query()->create([
            'assessment_id' => $assessment->id,
            'form_index' => 1,
            'version' => 1,
        ]);

        // Student A1 submits a passing attempt for Checkpoint Quiz (score 80%)
        Attempt::query()->create([
            'student_id' => $this->studentA1->id,
            'assessment_id' => $assessment->id,
            'form_id' => $form->id,
            'state' => 'graded',
            'score' => 80,
            'total_score' => 80,
            'max_score' => 100,
            'started_at' => now(),
            'submitted_at' => now(),
        ]);

        // Now Session 2 becomes accessible to Student A1!
        $this->actingAs($this->studentA1->user, 'sanctum')
            ->getJson("/api/student/groups/{$this->group1->id}/sessions/{$this->session2->id}")
            ->assertStatus(200);
    }

    public function test_session_scoped_ai_enforces_authorization(): void
    {
        // Release Session 1 for Group 1
        $this->actingAs($this->instructorA, 'sanctum')
            ->postJson("/api/instructor/groups/{$this->group1->id}/sessions/{$this->session1->id}/end");

        // Ask AI for Session 1 -> Allowed (200 OK)
        $this->actingAs($this->studentA1->user, 'sanctum')
            ->postJson("/api/student/groups/{$this->group1->id}/sessions/{$this->session1->id}/ai/ask", [
                'message' => 'What are the main concepts of Session 1?',
            ])->assertStatus(200);

        // Ask AI for Session 2 (LOCKED) -> Forbidden (403)
        $this->actingAs($this->studentA1->user, 'sanctum')
            ->postJson("/api/student/groups/{$this->group1->id}/sessions/{$this->session2->id}/ai/ask", [
                'message' => 'What is covered in Session 2?',
            ])->assertStatus(403);
    }

    public function test_playlist_synchronization_imports_items_without_automatically_releasing_sessions(): void
    {
        $payload = [
            'title' => 'Advanced Laravel Playlist',
            'external_id' => 'pl-999',
            'provider' => 'youtube',
            'items' => [
                [
                    'video_id' => 'vid_101',
                    'title' => 'Video for Session 1',
                    'sequence' => 1,
                    'course_session_id' => $this->session1->id,
                ],
                [
                    'video_id' => 'vid_102',
                    'title' => 'Video for Session 2',
                    'sequence' => 2,
                    'course_session_id' => $this->session2->id,
                ],
            ],
        ];

        $this->actingAs($this->instructorA, 'sanctum')
            ->postJson('/api/academic/playlists/sync', $payload)
            ->assertStatus(201);

        $this->assertDatabaseHas('playlists', ['external_id' => 'pl-999']);
        $this->assertDatabaseHas('playlist_items', ['video_id' => 'vid_101']);

        // Sessions should remain unreleased for Group 1 until instructor explicitly ends them
        $this->actingAs($this->studentA1->user, 'sanctum')
            ->getJson("/api/student/groups/{$this->group1->id}/sessions/{$this->session1->id}/video")
            ->assertStatus(403);
    }

    public function test_updating_student_diploma_scope_handles_external_id_without_duplicate_key_error(): void
    {
        $this->studentA1->update(['external_id' => 'std_000']);

        // Pre-create StudentProgress record with external_id
        \App\Models\StudentProgress::query()->updateOrCreate(
            ['student_id' => 'std_000', 'group_id' => $this->group1->name],
            ['diploma_id' => 'web_dev', 'current_module' => 1, 'current_session' => 1, 'status' => 'enrolled']
        );

        $admin = User::factory()->create();
        $admin->assignRole(RoleEnum::SYSTEM_ADMINISTRATOR->value);

        $response = $this->actingAs($admin, 'sanctum')
            ->putJson("/api/admin/users/{$this->studentA1->user->id}/academic-scope", [
                'diploma_node_id' => $this->group1->academic_node_id,
                'group_id' => $this->group1->id,
            ]);

        $response->assertStatus(200);
    }
}
