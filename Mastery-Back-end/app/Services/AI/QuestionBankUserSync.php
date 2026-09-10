<?php

namespace App\Services\AI;

use App\Enums\RoleEnum;
use App\Models\AcademicNode;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * V1 "sync-before-QB-call" for the compatibility columns the unchanged AI
 * Question Bank service selects from `users` (full_name, role, diploma_id,
 * group_id — see migration 2026_09_10_000003).
 *
 * These columns are NEVER authoritative:
 *   - full_name : copied from users.name
 *   - role      : derived from Spatie roles, mapped to the service's vocabulary
 *   - diploma_id: the slug of the *authorized* diploma for THIS request
 *                 (not "first scope"); authorization is checked first — an
 *                 instructor must have an academic_scope_assignments row for the
 *                 target diploma, no exceptions
 *   - group_id  : NULL for instructor V1 generation (the service only needs it
 *                 for student endpoints, which V1 does not use)
 *
 * No Observers. Phase 3 calls prepare() explicitly right before each generate
 * request. Repeated calls are safe (plain UPDATE, no model events, no
 * users.updated_at bump).
 */
class QuestionBankUserSync
{
    public function __construct(private readonly DiplomaSlugResolver $slugResolver)
    {
    }

    /**
     * @throws AuthorizationException  if the user may not generate for this diploma
     */
    public function prepare(User $user, AcademicNode $diplomaNode): void
    {
        $this->assertDiplomaNode($diplomaNode);
        $this->assertAuthorizedForDiploma($user, $diplomaNode);

        $role = $this->compatRole($user);

        // The service's get_current_instructor accepts only 'instructor' / 'admin'.
        if (! in_array($role, ['instructor', 'admin'], true)) {
            throw new AuthorizationException('This role cannot generate Question Bank content.');
        }

        DB::table('users')->where('id', $user->id)->update([
            'full_name' => $user->name,
            'role' => $role,
            'diploma_id' => $this->slugResolver->forNode($diplomaNode),
            'group_id' => null,
        ]);
    }

    /**
     * The compatibility value derived from Spatie roles. Never written back to
     * Spatie; only mirrored into users.role for the service's SELECT.
     */
    public function compatRole(User $user): ?string
    {
        $roles = $user->getRoleNames();

        if ($roles->contains(RoleEnum::INSTRUCTOR->value)) {
            return 'instructor';
        }

        $adminRoles = [
            RoleEnum::ACADEMIC_ADMINISTRATOR->value,
            RoleEnum::SYSTEM_ADMINISTRATOR->value,
            RoleEnum::CONTENT_REVIEWER->value,
        ];
        if ($roles->intersect($adminRoles)->isNotEmpty()) {
            return 'admin';
        }

        if ($roles->contains(RoleEnum::STUDENT->value)) {
            return 'student';
        }

        return null;
    }

    private function assertDiplomaNode(AcademicNode $node): void
    {
        if ($node->level !== 'diploma') {
            throw new AuthorizationException('Question Bank generation must target a diploma node.');
        }
    }

    /**
     * Authorization follows the project's authoritative assessment/question
     * conventions:
     *   - Academic Administrator: every diploma
     *     (AssessmentPolicy::update / QuestionPolicy, and
     *      InstructorScopeGuard::isPrivilegedAdmin()).
     *   - Instructor: only a diploma with an academic_scope_assignments row
     *     (App\Support\InstructorScopeGuard + the acceptance test
     *      Sprint3AcceptanceCriteriaTest::test_instructor_without_scope_cannot_view_grade_proposal
     *      — no scope rows => no access).
     *   - System Administrator: NOT permitted. AssessmentPolicy::update/create do
     *     not grant it, and AssessmentAuthorizationTest::
     *     test_system_administrator_cannot_manage_academic_assessments asserts a
     *     System Administrator is Forbidden from managing academic assessments.
     *   - Anyone else: denied.
     *
     * (LearningMaterialController::store()'s "unscoped instructor may pick any
     * diploma" is a documented one-off for material upload with a downstream
     * approval gate, not the general rule, and it is not used here.)
     */
    private function assertAuthorizedForDiploma(User $user, AcademicNode $diplomaNode): void
    {
        if ($user->hasRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value)) {
            return;
        }

        if ($user->hasRole(RoleEnum::INSTRUCTOR->value)
            && $user->academicScopeAssignments()
                ->where('diploma_node_id', $diplomaNode->id)
                ->exists()) {
            return;
        }

        throw new AuthorizationException(
            'You are not authorized to generate Question Bank content for this diploma.'
        );
    }
}
