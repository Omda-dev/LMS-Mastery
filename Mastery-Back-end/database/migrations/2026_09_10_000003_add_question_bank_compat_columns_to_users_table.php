<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Compatibility columns read by the unchanged AI Question Bank service.
 *
 * Its SQLAlchemy `User` model (AI/.../app/models/user.py, READ-ONLY) selects
 * `id, email, full_name, role, diploma_id, group_id, created_at` from `users`.
 * SQLAlchemy emits all mapped columns in every SELECT, so the query fails unless
 * `full_name`, `role`, `diploma_id`, `group_id` physically exist on the table.
 *
 * These columns exist ONLY to satisfy that SELECT. They are NOT authoritative:
 *   - role         -> Spatie roles remain the single source of truth.
 *   - diploma_id   -> derived from academic_scope_assignments / student_progress.
 *   - group_id     -> derived from student_progress / enrollment.
 *   - full_name    -> derived from users.name.
 *
 * All nullable, no defaults, no foreign keys (diploma_id / group_id hold the
 * service's slug strings, not our UUIDs). They are populated on demand by the
 * Laravel QuestionBank client immediately before each call to the service
 * (sync-before-call) — implemented in Phase 2, not here.
 *
 * Verified before adding: nothing in the Laravel codebase reads $user->role /
 * $user->full_name / $user->diploma_id / $user->group_id as attributes, and
 * UserResource computes its `role` key from getPrimaryRoleName() (Spatie),
 * not from a column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('full_name')->nullable();
            $table->string('role')->nullable();
            $table->string('diploma_id')->nullable();
            $table->string('group_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['full_name', 'role', 'diploma_id', 'group_id']);
        });
    }
};
