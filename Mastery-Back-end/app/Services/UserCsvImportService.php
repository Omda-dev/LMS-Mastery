<?php

namespace App\Services;

use App\Enums\RoleEnum;
use App\Http\Resources\UserResource;
use App\Models\AcademicNode;
use App\Models\AcademicScopeAssignment;
use App\Models\Enrollment;
use App\Models\Group;
use App\Models\StudentProgress;
use App\Models\User;
use App\Services\Notifications\InAppNotificationService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

class UserCsvImportService
{
    public function __construct(
        private readonly InAppNotificationService $notifications,
    ) {}

    /**
     * @return array{items: array<int, array<string, mixed>>, imported_count: int, skipped_count: int, errors: list<array{row: int, email: string, message: string}>}
     */
    public function import(UploadedFile $file, User $actor): array
    {
        $rows = $this->parse($file);
        $created = [];
        $errors = [];
        $seenEmails = [];

        foreach ($rows as $index => $row) {
            $line = $index + 2;
            $email = strtolower(trim((string) ($row['email'] ?? '')));
            $name = trim((string) ($row['name'] ?? $row['full_name'] ?? ''));

            if ($email === '' && $name === '') {
                continue;
            }

            if ($name === '' || strlen($name) < 3) {
                $errors[] = ['row' => $line, 'email' => $email, 'message' => 'Name is required (min 3 characters).'];
                continue;
            }

            if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $errors[] = ['row' => $line, 'email' => $email, 'message' => 'A valid email is required.'];
                continue;
            }

            if (isset($seenEmails[$email]) || User::query()->whereRaw('lower(email) = ?', [$email])->exists()) {
                $errors[] = ['row' => $line, 'email' => $email, 'message' => 'Email is already in use.'];
                continue;
            }

            $role = $this->resolveRole((string) ($row['role'] ?? 'student'));
            if ($role === null) {
                $errors[] = ['row' => $line, 'email' => $email, 'message' => 'Unknown role.'];
                continue;
            }

            if (
                $role === RoleEnum::SYSTEM_ADMINISTRATOR->value
                && ! $actor->hasRole(RoleEnum::SYSTEM_ADMINISTRATOR->value)
            ) {
                $errors[] = ['row' => $line, 'email' => $email, 'message' => 'Only a System Administrator can create that role.'];
                continue;
            }

            $status = $this->resolveStatus((string) ($row['status'] ?? 'active'));
            $seenEmails[$email] = true;

            $user = DB::transaction(function () use ($name, $email, $role, $status, $row) {
                $user = User::query()->create([
                    'name' => $name,
                    'email' => $email,
                    'password' => Str::password(12),
                    'status' => $status,
                ]);

                Role::findOrCreate($role, 'api');
                $user->syncRoles([$role]);
                if ($user->hasRole(RoleEnum::STUDENT->value)) {
                    $user->ensureStudentProfile();
                }

                $this->assignOptionalScope($user, (string) ($row['academic_scope'] ?? $row['scope'] ?? $row['group'] ?? ''));

                return $user->load(['roles', 'academicScopeAssignments.diplomaNode', 'academicScopeAssignments.group']);
            });

            $this->notifications->send($user, 'announcement', 'Your account is ready', 'An administrator imported your Mastery account.', 'profile');
            $created[] = UserResource::make($user)->resolve();
        }

        return [
            'items' => $created,
            'imported_count' => count($created),
            'skipped_count' => count($errors),
            'errors' => $errors,
        ];
    }

    /**
     * @return list<array<string, string>>
     */
    private function parse(UploadedFile $file): array
    {
        $handle = fopen($file->getRealPath(), 'rb');
        if ($handle === false) {
            return [];
        }

        $headerLine = fgets($handle);
        if ($headerLine === false) {
            fclose($handle);

            return [];
        }

        $headerLine = preg_replace('/^\xEF\xBB\xBF/', '', $headerLine) ?? $headerLine;
        $headers = array_map(fn ($item) => strtolower(trim((string) $item)), str_getcsv($headerLine));
        $rows = [];

        while (($values = fgetcsv($handle)) !== false) {
            if ($values === [null] || $values === false) {
                continue;
            }
            $row = [];
            foreach ($headers as $index => $header) {
                if ($header === '') {
                    continue;
                }
                $row[$header] = trim((string) ($values[$index] ?? ''));
            }
            $rows[] = $row;
            if (count($rows) >= 500) {
                break;
            }
        }

        fclose($handle);

        return $rows;
    }

    private function resolveRole(string $raw): ?string
    {
        $value = strtolower(trim($raw));
        if ($value === '') {
            return RoleEnum::STUDENT->value;
        }

        $map = [
            'student' => RoleEnum::STUDENT->value,
            'students' => RoleEnum::STUDENT->value,
            'instructor' => RoleEnum::INSTRUCTOR->value,
            'content reviewer' => RoleEnum::CONTENT_REVIEWER->value,
            'content_reviewer' => RoleEnum::CONTENT_REVIEWER->value,
            'content-reviewer' => RoleEnum::CONTENT_REVIEWER->value,
            'academic administrator' => RoleEnum::ACADEMIC_ADMINISTRATOR->value,
            'academic_administrator' => RoleEnum::ACADEMIC_ADMINISTRATOR->value,
            'academic-administrator' => RoleEnum::ACADEMIC_ADMINISTRATOR->value,
            'system administrator' => RoleEnum::SYSTEM_ADMINISTRATOR->value,
            'system_administrator' => RoleEnum::SYSTEM_ADMINISTRATOR->value,
            'system-administrator' => RoleEnum::SYSTEM_ADMINISTRATOR->value,
        ];

        return $map[$value] ?? (in_array($raw, RoleEnum::values(), true) ? $raw : null);
    }

    private function resolveStatus(string $raw): string
    {
        $value = strtolower(trim($raw));

        return in_array($value, ['inactive', 'disabled', '0'], true) ? 'inactive' : 'active';
    }

    private function assignOptionalScope(User $user, string $scope): void
    {
        $scope = trim($scope);
        if ($scope === '' || ! $user->hasAnyRole([RoleEnum::STUDENT->value, RoleEnum::INSTRUCTOR->value])) {
            return;
        }

        $group = Str::isUuid($scope)
            ? Group::query()->whereKey($scope)->first()
            : Group::query()->whereRaw('lower(name) = ?', [mb_strtolower($scope)])->first();

        if (! $group?->academic_node_id) {
            return;
        }

        if (strtolower((string) $group->status) !== 'active') {
            return;
        }

        AcademicScopeAssignment::query()->where('user_id', $user->id)->delete();
        AcademicScopeAssignment::query()->create([
            'user_id' => $user->id,
            'diploma_node_id' => $group->academic_node_id,
            'group_id' => $group->id,
        ]);

        if ($user->hasRole(RoleEnum::STUDENT->value)) {
            $student = $user->ensureStudentProfile();
            Enrollment::query()
                ->where('student_id', $student->id)
                ->where('group_id', '!=', $group->id)
                ->where('status', 'active')
                ->update(['status' => 'transferred', 'completed_at' => now()]);

            Enrollment::query()->updateOrCreate(
                ['student_id' => $student->id, 'group_id' => $group->id],
                ['status' => 'active', 'enrolled_at' => now(), 'completed_at' => null],
            );

            $diploma = AcademicNode::query()->find($group->academic_node_id);
            if ($diploma) {
                $targetGroupId = (string) $group->id;
                $targetGroupName = $group->name ?? $targetGroupId;
                $diplomaSlug = Str::slug($diploma->title, '_');

                $syncProgress = function (string $stId, string $grpId) use ($diplomaSlug) {
                    $stId = trim($stId);
                    $grpId = trim($grpId);
                    if ($stId === '' || $grpId === '') {
                        return;
                    }
                    try {
                        StudentProgress::query()->updateOrCreate(
                            ['student_id' => $stId, 'group_id' => $grpId],
                            [
                                'diploma_id' => $diplomaSlug,
                                'current_module' => 1,
                                'current_session' => 1,
                                'status' => 'enrolled',
                            ]
                        );
                    } catch (\Illuminate\Database\QueryException $e) {
                        if ($e->getCode() === '23505' || str_contains($e->getMessage(), '23505') || str_contains($e->getMessage(), 'unique constraint')) {
                            StudentProgress::query()
                                ->where('student_id', $stId)
                                ->where('group_id', $grpId)
                                ->update([
                                    'diploma_id' => $diplomaSlug,
                                    'status' => 'enrolled',
                                ]);
                        } else {
                            throw $e;
                        }
                    }
                };

                $syncProgress((string) $student->id, $targetGroupId);
                if ($targetGroupName !== $targetGroupId) {
                    $syncProgress((string) $student->id, $targetGroupName);
                }

                if ($student->external_id) {
                    $extId = trim((string) $student->external_id);
                    if ($extId !== '' && strtolower($extId) !== strtolower(trim((string) $student->id))) {
                        $syncProgress($extId, $targetGroupId);
                        if ($targetGroupName !== $targetGroupId) {
                            $syncProgress($extId, $targetGroupName);
                        }
                    }
                }
            }
        }
    }
}
