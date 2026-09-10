<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\AcademicNode;
use App\Models\AcademicScopeAssignment;
use App\Models\User;
use App\Services\AI\QuestionBankUserSync;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class QuestionBankUserSyncTest extends TestCase
{
    use RefreshDatabase;

    private function sync(): QuestionBankUserSync
    {
        return app(QuestionBankUserSync::class);
    }

    private function diploma(string $title): AcademicNode
    {
        return AcademicNode::query()->create(['level' => 'diploma', 'title' => $title, 'status' => 'active']);
    }

    private function seedModule(string $slug): void
    {
        DB::table('modules')->insert([
            'diploma_id' => $slug, 'module_id' => 1, 'module_name' => 'M', 'updated_at' => now(),
        ]);
    }

    private function compatRow(User $user): object
    {
        return DB::table('users')->where('id', $user->id)
            ->select('full_name', 'role', 'diploma_id', 'group_id')
            ->first();
    }

    public function test_syncs_compat_columns_from_canonical_laravel_data(): void
    {
        $diploma = $this->diploma('AI');
        $this->seedModule('ai');

        $instructor = User::factory()->create(['name' => 'Dr Jane']);
        $instructor->assignRole(RoleEnum::INSTRUCTOR->value);
        AcademicScopeAssignment::query()->create([
            'user_id' => $instructor->id,
            'diploma_node_id' => $diploma->id,
            'group_id' => null,
        ]);

        $this->sync()->prepare($instructor, $diploma);

        $row = $this->compatRow($instructor);
        $this->assertSame('Dr Jane', $row->full_name);
        $this->assertSame('instructor', $row->role);
        $this->assertSame('ai', $row->diploma_id);
        $this->assertNull($row->group_id);
    }

    public function test_academic_administrator_maps_to_admin_role(): void
    {
        $diploma = $this->diploma('AI');
        $academic = User::factory()->create();
        $academic->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);

        $this->sync()->prepare($academic, $diploma);

        $this->assertSame('admin', $this->compatRow($academic)->role);
    }

    public function test_diploma_id_derives_from_the_request_context_not_the_first_scope(): void
    {
        $ai = $this->diploma('AI');
        $fullStack = $this->diploma('Full Stack');
        $this->seedModule('ai');
        $this->seedModule('full_stack');

        $instructor = User::factory()->create();
        $instructor->assignRole(RoleEnum::INSTRUCTOR->value);
        // First scope row is the AI diploma.
        AcademicScopeAssignment::query()->create(['user_id' => $instructor->id, 'diploma_node_id' => $ai->id, 'group_id' => null]);
        AcademicScopeAssignment::query()->create(['user_id' => $instructor->id, 'diploma_node_id' => $fullStack->id, 'group_id' => null]);

        $this->sync()->prepare($instructor, $fullStack);

        $this->assertSame('full_stack', $this->compatRow($instructor)->diploma_id);
    }

    public function test_scoped_instructor_cannot_sync_for_an_unassigned_diploma(): void
    {
        $assigned = $this->diploma('AI');
        $other = $this->diploma('Full Stack');

        $instructor = User::factory()->create();
        $instructor->assignRole(RoleEnum::INSTRUCTOR->value);
        AcademicScopeAssignment::query()->create(['user_id' => $instructor->id, 'diploma_node_id' => $assigned->id, 'group_id' => null]);

        try {
            $this->sync()->prepare($instructor, $other);
            $this->fail('Expected AuthorizationException');
        } catch (AuthorizationException) {
            // expected
        }

        $row = $this->compatRow($instructor);
        $this->assertNull($row->role);
        $this->assertNull($row->diploma_id);
    }

    public function test_instructor_with_no_academic_scope_is_denied(): void
    {
        // Authoritative pattern: InstructorScopeGuard gives an unscoped instructor
        // an empty scope, and Sprint3AcceptanceCriteriaTest asserts they are
        // Forbidden on scoped resources. Generation follows the same rule.
        $diploma = $this->diploma('AI');
        $this->seedModule('ai');

        $instructor = User::factory()->create();
        $instructor->assignRole(RoleEnum::INSTRUCTOR->value);

        try {
            $this->sync()->prepare($instructor, $diploma);
            $this->fail('Expected AuthorizationException');
        } catch (AuthorizationException) {
            // expected
        }

        $row = $this->compatRow($instructor);
        $this->assertNull($row->role);
        $this->assertNull($row->diploma_id);
    }

    public function test_a_student_cannot_sync_for_generation(): void
    {
        $diploma = $this->diploma('AI');
        $student = User::factory()->create();
        $student->assignRole(RoleEnum::STUDENT->value);

        $this->expectException(AuthorizationException::class);
        $this->sync()->prepare($student, $diploma);
    }

    public function test_a_system_administrator_is_not_privileged_for_generation(): void
    {
        // AssessmentPolicy does not grant System Administrator, and
        // AssessmentAuthorizationTest asserts they cannot manage academic
        // assessments — generation follows the same rule.
        $diploma = $this->diploma('AI');
        $system = User::factory()->create();
        $system->assignRole(RoleEnum::SYSTEM_ADMINISTRATOR->value);

        $this->expectException(AuthorizationException::class);
        $this->sync()->prepare($system, $diploma);
    }

    public function test_sync_does_not_bump_users_updated_at(): void
    {
        $diploma = $this->diploma('AI');
        $academic = User::factory()->create();
        $academic->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);
        $before = DB::table('users')->where('id', $academic->id)->value('updated_at');

        $this->sync()->prepare($academic, $diploma);

        $this->assertSame(
            (string) $before,
            (string) DB::table('users')->where('id', $academic->id)->value('updated_at'),
        );
    }
}
