<?php

namespace App\Http\Controllers\Api;

use App\Actions\Academic\SyncAcademicStructureSessions;
use App\Enums\RoleEnum;
use App\Http\Controllers\Controller;
use App\Models\AcademicNode;
use App\Models\Group;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AcademicStructureController extends Controller
{
    /**
     * Diploma, course and session titles are slugged and sent to the AI
     * service, so they have to stay latin: letters, digits, spaces, "-" and "_"
     * only, with at least one letter so a title like "123" is rejected.
     */
    private const TITLE_PATTERN = '/^(?=.*[A-Za-z])[A-Za-z0-9 _-]+$/';

    private const TITLE_MESSAGE = 'Use English letters and numbers only (spaces, - and _ allowed), and include at least one letter.';

    /**
     * @return array<int, string>
     */
    private static function titleRules(string ...$extra): array
    {
        return array_merge(
            ['string', 'max:25', 'regex:'.self::TITLE_PATTERN],
            $extra,
        );
    }

    public function index(Request $request): JsonResponse
    {
        $this->authorizeViewer($request);

        $nodes = AcademicNode::query()
            ->where('level', 'diploma')
            ->with(['children.children', 'groups'])
            ->orderBy('created_at')
            ->get();

        $allowedGroupIds = null;
        $isScopedInstructor = $request->user()->hasRole(RoleEnum::INSTRUCTOR->value)
            && ! $request->user()->hasAnyRole([
                RoleEnum::ACADEMIC_ADMINISTRATOR->value,
                RoleEnum::ADMINISTRATOR->value,
            ]);

        if ($isScopedInstructor) {
            $assignments = $request->user()->academicScopeAssignments()->get();
            $allowedDiplomaIds = $assignments->pluck('diploma_node_id')->filter()->unique()->all();
            $allowedGroupIds = $assignments->pluck('group_id')->filter()->unique()->all();
            $nodes = $nodes->whereIn('id', $allowedDiplomaIds)->values();
        }

        $diplomas = $nodes->map(
            fn (AcademicNode $diploma) => $this->diplomaData($request, $diploma, $allowedGroupIds)
        );

        return $this->success($diplomas, 'Academic structure retrieved successfully');
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeAcademic($request);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:25'],
            'sessions' => ['sometimes', 'array'],
            'sessions.*.title' => self::titleRules('required', 'distinct:ignore_case'),
            'courses' => ['sometimes', 'array'],
            'courses.*.title' => self::titleRules('required', 'distinct:ignore_case'),
            'courses.*.sessions' => ['sometimes', 'array'],
            'courses.*.sessions.*.title' => self::titleRules('required'),
        ], [
            'sessions.*.title.regex' => self::TITLE_MESSAGE,
            'courses.*.title.regex' => self::TITLE_MESSAGE,
            'courses.*.sessions.*.title.regex' => self::TITLE_MESSAGE,
        ]);

        if ($this->diplomaTitleTaken($validated['name'])) {
            return $this->error('diploma already exists', 422);
        }

        try {
            $diploma = DB::transaction(function () use ($validated) {
                $diploma = AcademicNode::create([
                    'level' => 'diploma',
                    'title' => trim($validated['name']),
                    'status' => 'active',
                ]);

                foreach ($validated['sessions'] ?? [] as $session) {
                    $diploma->children()->create([
                        'level' => 'session',
                        'title' => trim($session['title']),
                        'status' => 'active',
                    ]);
                }

                foreach ($validated['courses'] ?? [] as $course) {
                    $courseNode = $diploma->children()->create([
                        'level' => 'course',
                        'title' => trim($course['title']),
                        'status' => 'active',
                    ]);

                    $this->assertUniqueTitlesInList(
                        array_map(fn ($item) => trim((string) ($item['title'] ?? '')), $course['sessions'] ?? []),
                        'session',
                        'course',
                    );

                    foreach ($course['sessions'] ?? [] as $session) {
                        $courseNode->children()->create([
                            'level' => 'session',
                            'title' => trim($session['title']),
                            'status' => 'active',
                        ]);
                    }
                }

                return $diploma;
            });
        } catch (QueryException $exception) {
            if ($this->isUniqueConstraintFailure($exception)) {
                return $this->error('diploma already exists', 422);
            }

            throw $exception;
        }

        app(SyncAcademicStructureSessions::class)->handle($diploma);

        return $this->success(
            $this->diplomaData($request, $diploma->load('children.children')),
            'Diploma and sessions created successfully',
            201,
        );
    }

    public function update(Request $request, AcademicNode $node): JsonResponse
    {
        $this->authorizeAcademic($request);
        abort_unless(in_array($node->level, ['diploma', 'course', 'session'], true), 404);

        $validated = $request->validate([
            'title' => self::titleRules('required_without_all:name,sessions,courses', 'nullable'),
            'name' => self::titleRules('required_without_all:title,sessions,courses', 'nullable'),
            'sessions' => ['sometimes', 'array', 'min:1'],
            'sessions.*.title' => self::titleRules('required', 'distinct:ignore_case'),
            'courses' => ['sometimes', 'array', 'min:1'],
            'courses.*.title' => self::titleRules('required', 'distinct:ignore_case'),
            'courses.*.sessions' => ['sometimes', 'array'],
            'courses.*.sessions.*.title' => self::titleRules('required'),
        ], [
            'title.regex' => self::TITLE_MESSAGE,
            'name.regex' => self::TITLE_MESSAGE,
            'sessions.*.title.regex' => self::TITLE_MESSAGE,
            'courses.*.title.regex' => self::TITLE_MESSAGE,
            'courses.*.sessions.*.title.regex' => self::TITLE_MESSAGE,
        ]);

        if (! empty($validated['sessions']) && ! in_array($node->level, ['diploma', 'course'], true)) {
            return $this->error('Sessions can only be added to a diploma or course.', 422);
        }

        if (! empty($validated['courses']) && $node->level !== 'diploma') {
            return $this->error('Courses can only be added to a diploma.', 422);
        }

        DB::transaction(function () use ($validated, $node): void {
            $title = trim((string) ($validated['title'] ?? $validated['name'] ?? ''));
            if ($title !== '') {
                if ($node->level === 'diploma' && $this->diplomaTitleTaken($title, $node->id)) {
                    abort(422, 'diploma already exists');
                }
                if (in_array($node->level, ['course', 'session'], true) && $this->siblingTitleTaken($node, $title)) {
                    abort(422, $node->level === 'course'
                        ? "A course named “{$title}” already exists for this diploma."
                        : "A session named “{$title}” already exists in this course.");
                }
                $node->update(['title' => $title]);
            }

            $existing = $node->children()
                ->where('level', 'session')
                ->pluck('title')
                ->map(fn ($sessionTitle) => mb_strtolower((string) $sessionTitle))
                ->all();

            foreach ($validated['sessions'] ?? [] as $session) {
                $sessionTitle = trim($session['title']);
                if (in_array(mb_strtolower($sessionTitle), $existing, true)) {
                    abort(422, $node->level === 'course'
                        ? "A session named “{$sessionTitle}” already exists in this course."
                        : "A session named “{$sessionTitle}” already exists for this diploma.");
                }

                $node->children()->create([
                    'level' => 'session',
                    'title' => $sessionTitle,
                    'status' => 'active',
                ]);
                $existing[] = mb_strtolower($sessionTitle);
            }

            $existingCourses = $node->children()
                ->where('level', 'course')
                ->pluck('title')
                ->map(fn ($courseTitle) => mb_strtolower((string) $courseTitle))
                ->all();

            foreach ($validated['courses'] ?? [] as $course) {
                $courseTitle = trim($course['title']);
                if (in_array(mb_strtolower($courseTitle), $existingCourses, true)) {
                    abort(422, "A course named “{$courseTitle}” already exists for this diploma.");
                }

                $courseNode = $node->children()->create([
                    'level' => 'course',
                    'title' => $courseTitle,
                    'status' => 'active',
                ]);
                $existingCourses[] = mb_strtolower($courseTitle);

                $this->assertUniqueTitlesInList(
                    array_map(fn ($item) => trim((string) ($item['title'] ?? '')), $course['sessions'] ?? []),
                    'session',
                    'course',
                );

                foreach ($course['sessions'] ?? [] as $session) {
                    $sessionTitle = trim($session['title']);
                    $courseNode->children()->create([
                        'level' => 'session',
                        'title' => $sessionTitle,
                        'status' => 'active',
                    ]);
                }
            }
        });

        $diploma = $this->rootDiploma($node->fresh());

        if ($diploma) {
            app(SyncAcademicStructureSessions::class)->handle($diploma);
        }

        return $this->success(
            $this->diplomaData($request, $diploma->fresh()->load('children.children')),
            ucfirst($node->level).' updated successfully',
        );
    }

    public function destroy(Request $request, AcademicNode $node): JsonResponse
    {
        abort_unless(in_array($node->level, ['diploma', 'course', 'session'], true), 404);

        if ($request->user()->hasRole(RoleEnum::INSTRUCTOR->value)) {
            abort_unless($request->user()->can('structure.update'), 403);
            abort_if($node->deletion_requested_at, 409, 'A deletion request is already pending.');
            $node->update([
                'deletion_requested_at' => now(),
                'deletion_requested_by' => $request->user()->id,
            ]);
            $diploma = $this->rootDiploma($node);

            return $this->success(
                $this->diplomaData($request, $diploma->fresh()->load('children.children')),
                ucfirst($node->level).' deletion request submitted for approval',
            );
        }

        $this->authorizeDeletion($request);

        if ($node->level === 'diploma') {
            $id = $node->id;
            DB::transaction(fn () => $node->delete());

            return $this->success(['id' => $id, 'level' => 'diploma', 'deleted' => true], 'Diploma and its sessions deleted successfully');
        }

        $diploma = $this->rootDiploma($node);
        $node->delete();

        return $this->success(
            $this->diplomaData($request, $diploma->fresh()->load('children.children')),
            ucfirst($node->level).' deleted successfully',
        );
    }

    public function reviewDeletion(Request $request, AcademicNode $node): JsonResponse
    {
        $this->authorizeDeletion($request);
        abort_unless(in_array($node->level, ['diploma', 'course', 'session'], true), 404);
        abort_unless($node->deletion_requested_at, 409, 'This academic node has no pending deletion request.');
        $validated = $request->validate(['decision' => ['required', Rule::in(['approve', 'reject'])]]);
        $diploma = $this->rootDiploma($node);

        if ($validated['decision'] === 'reject') {
            $node->update(['deletion_requested_at' => null, 'deletion_requested_by' => null]);

            return $this->success(
                $this->diplomaData($request, $diploma->fresh()->load('children.children')),
                'Deletion request rejected',
            );
        }

        $nodeId = $node->id;
        $nodeLevel = $node->level;
        $node->delete();

        if ($nodeLevel === 'diploma') {
            return $this->success(['id' => $nodeId, 'level' => 'diploma', 'deleted' => true], 'Diploma and its sessions deleted successfully');
        }

        return $this->success(
            $this->diplomaData($request, $diploma->fresh()->load('children.children')),
            'Session deleted successfully',
        );
    }

    private function diplomaData(Request $request, AcademicNode $diploma, ?array $allowedGroupIds = null): array
    {
        $canManage = $this->canManageStructure($request);
        $canDelete = $this->canDelete($request);
        $canRequestDelete = $request->user()->hasRole(RoleEnum::INSTRUCTOR->value);
        $diploma->loadMissing(['children.children', 'groups']);
        $sessions = $diploma->children->where('level', 'session')
            ->concat($diploma->children->where('level', 'course')->flatMap->children->where('level', 'session'))
            ->values()
            ->map(fn (AcademicNode $session) => [
                'id' => $session->id,
                'title' => $session->title,
                'name' => $session->title,
                'status' => $session->status,
                'deletion_status' => $session->deletion_requested_at ? 'requested' : 'none',
                'permissions' => ['update' => $canManage, 'delete' => $canDelete || $canRequestDelete, 'review_deletion' => $canDelete],
            ]);
        $groups = $diploma->groups
            ->when($allowedGroupIds !== null, fn ($collection) => $collection->whereIn('id', $allowedGroupIds))
            ->sortBy('name')
            ->values()
            ->map(fn ($group) => [
                'id' => $group->id,
                'name' => $group->name,
                'status' => Group::normalizeLifecycleStatus($group->status),
                'student_count' => $group->assignedStudentCount(),
                'instructor_count' => $group->instructorAssignmentCount(),
                'can_activate' => $group->meetsActivationStaffing(),
                'diploma_id' => $diploma->id,
                'diploma_node_id' => $diploma->id,
                'created_at' => $group->created_at?->toISOString(),
            ]);
        $courses = $diploma->children->where('level', 'course')
            ->sortBy(fn (AcademicNode $course) => [$course->created_at?->timestamp ?? 0, (string) $course->id])
            ->values()
            ->map(fn (AcademicNode $course) => [
                'id' => $course->id,
                'title' => $course->title,
                'name' => $course->title,
                'status' => $course->status,
                'deletion_status' => $course->deletion_requested_at ? 'requested' : 'none',
                'permissions' => ['update' => $canManage, 'delete' => $canDelete || $canRequestDelete, 'review_deletion' => $canDelete],
                'session_nodes' => $course->children->where('level', 'session')
                    ->sortBy(fn (AcademicNode $session) => [$session->created_at?->timestamp ?? 0, (string) $session->id])
                    ->values()
                    ->map(fn (AcademicNode $session) => [
                        'id' => $session->id,
                        'title' => $session->title,
                        'name' => $session->title,
                        'status' => $session->status,
                        'created_at' => $session->created_at?->toISOString(),
                        'deletion_status' => $session->deletion_requested_at ? 'requested' : 'none',
                        'permissions' => ['update' => $canManage, 'delete' => $canDelete || $canRequestDelete, 'review_deletion' => $canDelete],
                    ]),
            ]);

        return [
            'id' => $diploma->id,
            'name' => $diploma->title,
            'title' => $diploma->title,
            'type' => 'diploma',
            'kind' => 'diploma',
            'status' => ucfirst($diploma->status),
            'deletion_status' => $diploma->deletion_requested_at ? 'requested' : 'none',
            'sessions' => $sessions->count(),
            'session_list' => $sessions->pluck('title')->all(),
            'session_nodes' => $sessions,
            'course_nodes' => $courses,
            'groups' => $groups,
            'permissions' => ['update' => $canManage, 'delete' => $canDelete || $canRequestDelete, 'review_deletion' => $canDelete],
        ];
    }

    private function rootDiploma(AcademicNode $node): AcademicNode
    {
        if ($node->level === 'diploma') {
            return $node;
        }

        $parent = $node->parent;

        return $parent->level === 'diploma' ? $parent : $parent->parent;
    }

    private function siblingTitleTaken(AcademicNode $node, string $title): bool
    {
        $normalized = mb_strtolower(trim($title));
        if ($normalized === '' || ! $node->parent_id) {
            return false;
        }

        return AcademicNode::query()
            ->where('parent_id', $node->parent_id)
            ->where('level', $node->level)
            ->where('id', '!=', $node->id)
            ->whereRaw('LOWER(TRIM(title)) = ?', [$normalized])
            ->exists();
    }

    /**
     * @param  list<string>  $titles
     */
    private function assertUniqueTitlesInList(array $titles, string $kind, string $scope): void
    {
        $seen = [];
        foreach ($titles as $title) {
            $normalized = mb_strtolower(trim($title));
            if ($normalized === '') {
                continue;
            }
            if (isset($seen[$normalized])) {
                abort(422, $scope === 'course'
                    ? "A {$kind} named “{$title}” already exists in this course."
                    : "A {$kind} named “{$title}” already exists for this diploma.");
            }
            $seen[$normalized] = true;
        }
    }

    private function diplomaTitleTaken(string $title, ?string $ignoreId = null): bool
    {
        $normalized = mb_strtolower(trim($title));
        if ($normalized === '') {
            return false;
        }

        return AcademicNode::query()
            ->where('level', 'diploma')
            ->when($ignoreId, fn ($query) => $query->where('id', '!=', $ignoreId))
            ->whereRaw('LOWER(TRIM(title)) = ?', [$normalized])
            ->exists();
    }

    private function isUniqueConstraintFailure(QueryException $exception): bool
    {
        $code = (string) $exception->getCode();
        $message = $exception->getMessage();

        return $code === '23505'
            || str_contains($message, '23505')
            || str_contains($message, 'UNIQUE constraint failed')
            || str_contains($message, 'academic_nodes_unique_diploma_title');
    }

    private function authorizeAcademic(Request $request): void
    {
        abort_unless($request->user()->hasRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value), 403);
    }

    private function authorizeViewer(Request $request): void
    {
        abort_unless($request->user()->hasAnyRole([
            RoleEnum::INSTRUCTOR->value,
            RoleEnum::ACADEMIC_ADMINISTRATOR->value,
            RoleEnum::ADMINISTRATOR->value,
        ]), 403);
    }

    private function authorizeDeletion(Request $request): void
    {
        abort_unless($this->canDelete($request), 403);
    }

    private function canDelete(Request $request): bool
    {
        return $request->user()->hasRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);
    }

    private function canManageStructure(Request $request): bool
    {
        return $request->user()->hasRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);
    }
}
