<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\AcademicNode;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AcademicStructureApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class, RolePermissionSeeder::class]);
    }

    public function test_names_are_limited_to_twenty_five_characters(): void
    {
        $administrator = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);

        $this->actingAs($administrator, 'sanctum')->postJson('/api/academic/structure', [
            'name' => str_repeat('A', 26),
            'sessions' => [['title' => str_repeat('B', 26)]],
        ])->assertUnprocessable()->assertJsonValidationErrors(['name', 'sessions.0.title']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function rejectedTitleProvider(): array
    {
        return [
            'digits only' => ['123'],
            'arabic' => ['المقدمة'],
            'arabic mixed with latin' => ['مقدمة SQL'],
            'punctuation' => ['Course #1'],
            'parentheses' => ['Session (1)'],
            'plus signs' => ['C++ Basics'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('rejectedTitleProvider')]
    public function test_course_and_session_titles_reject_invalid_characters(string $title): void
    {
        $administrator = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);

        $this->actingAs($administrator, 'sanctum')->postJson('/api/academic/structure', [
            'name' => 'Full Stack',
            'courses' => [[
                'title' => $title,
                'sessions' => [['title' => $title]],
            ]],
        ])->assertUnprocessable()->assertJsonValidationErrors([
            'courses.0.title',
            'courses.0.sessions.0.title',
        ]);
    }

    public function test_course_and_session_titles_accept_letters_digits_spaces_and_dashes(): void
    {
        $administrator = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);

        $this->actingAs($administrator, 'sanctum')->postJson('/api/academic/structure', [
            'name' => 'Full Stack',
            'courses' => [[
                'title' => 'Web-Dev_101',
                'sessions' => [['title' => 'Session 1']],
            ]],
        ])->assertCreated();

        $this->assertDatabaseHas('academic_nodes', ['level' => 'course', 'title' => 'Web-Dev_101']);
        $this->assertDatabaseHas('academic_nodes', ['level' => 'session', 'title' => 'Session 1']);
    }

    public function test_renaming_a_session_enforces_the_title_rule(): void
    {
        $administrator = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $diploma = AcademicNode::create(['level' => 'diploma', 'title' => 'Full Stack', 'status' => 'active']);
        $session = $diploma->children()->create(['level' => 'session', 'title' => 'Session 1', 'status' => 'active']);

        $this->actingAs($administrator, 'sanctum')
            ->patchJson("/api/academic/structure/{$session->id}", ['title' => 'الجلسة الأولى'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['title']);

        $this->assertDatabaseHas('academic_nodes', ['id' => $session->id, 'title' => 'Session 1']);
    }

    public function test_instructor_requests_diploma_deletion_without_deleting_it(): void
    {
        $instructor = $this->userWithRole(RoleEnum::INSTRUCTOR);
        $diploma = AcademicNode::create(['level' => 'diploma', 'title' => 'Web Diploma', 'status' => 'active']);

        $this->actingAs($instructor, 'sanctum')
            ->deleteJson("/api/academic/structure/{$diploma->id}")
            ->assertOk()
            ->assertJsonPath('data.deletion_status', 'requested');

        $this->assertDatabaseHas('academic_nodes', ['id' => $diploma->id]);
        $this->assertDatabaseHas('academic_nodes', ['id' => $diploma->id, 'deletion_requested_by' => $instructor->id]);
    }

    public function test_academic_administrator_deletes_diploma_and_sessions(): void
    {
        $administrator = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $diploma = AcademicNode::create(['level' => 'diploma', 'title' => 'Web Diploma', 'status' => 'active']);
        $session = $diploma->children()->create(['level' => 'session', 'title' => 'React Basics', 'status' => 'active']);

        $this->actingAs($administrator, 'sanctum')
            ->deleteJson("/api/academic/structure/{$diploma->id}")
            ->assertOk();

        $this->assertDatabaseMissing('academic_nodes', ['id' => $diploma->id]);
        $this->assertDatabaseMissing('academic_nodes', ['id' => $session->id]);
    }

    public function test_academic_administrator_can_add_sessions_when_editing_a_diploma(): void
    {
        $administrator = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $diploma = AcademicNode::create(['level' => 'diploma', 'title' => 'Web Diploma', 'status' => 'active']);
        $diploma->children()->create(['level' => 'session', 'title' => 'React Basics', 'status' => 'active']);

        $this->actingAs($administrator, 'sanctum')
            ->patchJson("/api/academic/structure/{$diploma->id}", [
                'title' => 'Web Diploma',
                'sessions' => [['title' => 'Node APIs']],
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('academic_nodes', [
            'parent_id' => $diploma->id,
            'level' => 'session',
            'title' => 'Node APIs',
        ]);
    }

    public function test_academic_administrator_creates_a_diploma_with_courses_and_sessions(): void
    {
        $administrator = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);

        $response = $this->actingAs($administrator, 'sanctum')->postJson('/api/academic/structure', [
            'name' => 'Full Stack',
            'courses' => [
                ['title' => 'Course 1', 'sessions' => [['title' => 'Session 1'], ['title' => 'Session 2']]],
                ['title' => 'Course 2', 'sessions' => [['title' => 'Session 3'], ['title' => 'Session 4']]],
            ],
        ])->assertCreated();

        $response->assertJsonPath('data.name', 'Full Stack');
        $response->assertJsonPath('data.sessions', 4);
        $response->assertJsonCount(2, 'data.course_nodes');
        $response->assertJsonCount(2, 'data.course_nodes.0.session_nodes');

        $diplomaId = $response->json('data.id');
        $diploma = AcademicNode::where('level', 'diploma')->where('id', $diplomaId)->firstOrFail();
        $this->assertDatabaseHas('academic_nodes', ['parent_id' => $diploma->id, 'level' => 'course', 'title' => 'Course 1']);

        $course = AcademicNode::where('level', 'course')->where('title', 'Course 1')->firstOrFail();
        $this->assertDatabaseHas('academic_nodes', ['parent_id' => $course->id, 'level' => 'session', 'title' => 'Session 1']);
    }

    public function test_academic_administrator_can_add_courses_to_an_existing_diploma(): void
    {
        $administrator = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $diploma = AcademicNode::create(['level' => 'diploma', 'title' => 'Full Stack', 'status' => 'active']);
        $diploma->children()->create(['level' => 'course', 'title' => 'Course 1', 'status' => 'active']);

        $this->actingAs($administrator, 'sanctum')
            ->patchJson("/api/academic/structure/{$diploma->id}", [
                'title' => 'Full Stack',
                'courses' => [['title' => 'Course 2'], ['title' => 'Course 3']],
            ])
            ->assertOk()
            ->assertJsonCount(3, 'data.course_nodes');

        $this->assertDatabaseHas('academic_nodes', ['parent_id' => $diploma->id, 'level' => 'course', 'title' => 'Course 2']);
        $this->assertDatabaseHas('academic_nodes', ['parent_id' => $diploma->id, 'level' => 'course', 'title' => 'Course 3']);
    }

    public function test_adding_a_duplicate_course_name_is_rejected(): void
    {
        $administrator = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $diploma = AcademicNode::create(['level' => 'diploma', 'title' => 'Full Stack', 'status' => 'active']);
        $diploma->children()->create(['level' => 'course', 'title' => 'Course 1', 'status' => 'active']);

        $this->actingAs($administrator, 'sanctum')
            ->patchJson("/api/academic/structure/{$diploma->id}", [
                'title' => 'Full Stack',
                'courses' => [['title' => 'course 1']],
            ])
            ->assertStatus(422);
    }

    public function test_academic_administrator_can_add_sessions_to_a_course(): void
    {
        $administrator = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $diploma = AcademicNode::create(['level' => 'diploma', 'title' => 'Full Stack', 'status' => 'active']);
        $course = $diploma->children()->create(['level' => 'course', 'title' => 'Course 1', 'status' => 'active']);

        $this->actingAs($administrator, 'sanctum')
            ->patchJson("/api/academic/structure/{$course->id}", [
                'title' => 'Course 1',
                'sessions' => [['title' => 'Session 1']],
            ])
            ->assertOk();

        $this->assertDatabaseHas('academic_nodes', [
            'parent_id' => $course->id,
            'level' => 'session',
            'title' => 'Session 1',
        ]);
    }

    public function test_instructor_cannot_create_a_diploma(): void
    {
        $instructor = $this->userWithRole(RoleEnum::INSTRUCTOR);

        $this->actingAs($instructor, 'sanctum')->postJson('/api/academic/structure', [
            'name' => 'Web Diploma',
            'sessions' => [['title' => 'React Basics']],
        ])->assertForbidden();
    }

    private function userWithRole(RoleEnum $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role->value);

        return $user;
    }
}
