<?php

namespace Database\Seeders;

use App\Enums\RoleEnum;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RoleSeeder extends Seeder
{
    public function run(): void
    {
        foreach (RoleEnum::cases() as $roleEnum) {
            $this->mergeAliasesInto($roleEnum);
        }

        Role::query()
            ->where('guard_name', 'api')
            ->whereNotIn('name', RoleEnum::values())
            ->get()
            ->each(function (Role $role): void {
                $role->delete();
            });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function mergeAliasesInto(RoleEnum $roleEnum): void
    {
        $canonicalName = $roleEnum->value;
        $normalized = $this->normalize($canonicalName);

        $matches = Role::query()
            ->where('guard_name', 'api')
            ->get()
            ->filter(fn (Role $role) => $this->normalize($role->name) === $normalized
                || in_array($this->normalize($role->name), $this->extraAliases($roleEnum), true));

        $canonical = $matches->firstWhere('name', $canonicalName) ?? $matches->first();

        if (! $canonical) {
            Role::firstOrCreate([
                'name' => $canonicalName,
                'guard_name' => 'api',
            ]);

            return;
        }

        if ($canonical->name !== $canonicalName) {
            $canonical->name = $canonicalName;
            $canonical->save();
        }

        foreach ($matches as $duplicate) {
            if ((int) $duplicate->id === (int) $canonical->id) {
                continue;
            }

            $this->reassignThenDelete($duplicate, $canonical);
        }
    }

    /**
     * @return list<string>
     */
    private function extraAliases(RoleEnum $roleEnum): array
    {
        return match ($roleEnum) {
            RoleEnum::SYSTEM_ADMINISTRATOR => ['administrator'],
            default => [],
        };
    }

    private function normalize(string $name): string
    {
        return strtolower(trim((string) preg_replace('/\s+/', ' ', str_replace('_', ' ', $name))));
    }

    private function reassignThenDelete(Role $from, Role $to): void
    {
        $roleKey = config('permission.column_names.role_pivot_key') ?? 'role_id';
        $permissionKey = config('permission.column_names.permission_pivot_key') ?? 'permission_id';
        $modelKey = config('permission.column_names.model_morph_key') ?? 'model_id';

        DB::table('model_has_roles')
            ->where($roleKey, $from->id)
            ->get()
            ->each(function ($row) use ($from, $to, $roleKey, $modelKey): void {
                $already = DB::table('model_has_roles')
                    ->where($roleKey, $to->id)
                    ->where($modelKey, $row->{$modelKey})
                    ->where('model_type', $row->model_type)
                    ->exists();

                if ($already) {
                    DB::table('model_has_roles')
                        ->where($roleKey, $from->id)
                        ->where($modelKey, $row->{$modelKey})
                        ->where('model_type', $row->model_type)
                        ->delete();

                    return;
                }

                DB::table('model_has_roles')
                    ->where($roleKey, $from->id)
                    ->where($modelKey, $row->{$modelKey})
                    ->where('model_type', $row->model_type)
                    ->update([$roleKey => $to->id]);
            });

        DB::table('role_has_permissions')
            ->where($roleKey, $from->id)
            ->get()
            ->each(function ($row) use ($from, $to, $roleKey, $permissionKey): void {
                $already = DB::table('role_has_permissions')
                    ->where($roleKey, $to->id)
                    ->where($permissionKey, $row->{$permissionKey})
                    ->exists();

                if ($already) {
                    DB::table('role_has_permissions')
                        ->where($roleKey, $from->id)
                        ->where($permissionKey, $row->{$permissionKey})
                        ->delete();

                    return;
                }

                DB::table('role_has_permissions')
                    ->where($roleKey, $from->id)
                    ->where($permissionKey, $row->{$permissionKey})
                    ->update([$roleKey => $to->id]);
            });

        $from->delete();
    }
}
