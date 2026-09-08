<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'mfa_secret')) {
            Schema::table('users', function (Blueprint $table) {
                $table->text('mfa_secret')->nullable();
                $table->timestamp('mfa_confirmed_at')->nullable();
            });
        }

        if (! Schema::hasTable('mfa_challenges')) {
            Schema::create('mfa_challenges', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->timestamp('expires_at');
                $table->timestamp('consumed_at')->nullable();
                $table->timestamps();
                $table->index(['user_id', 'expires_at']);
            });
        }

        if (! Schema::hasTable('audit_events')) {
            Schema::create('audit_events', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('event_type', 40);
                $table->string('action', 80);
                $table->string('source_ip', 64)->nullable();
                $table->string('outcome', 24);
                $table->json('metadata')->nullable();
                $table->timestamp('occurred_at');
                $table->timestamps();
                $table->index(['event_type', 'outcome', 'occurred_at']);
            });
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE attempts DROP CONSTRAINT IF EXISTS attempts_status_check');
        }

        $this->addColumnIfMissing('attempts', 'attempt_number', fn (Blueprint $table) => $table->unsignedSmallInteger('attempt_number')->default(1));
        $this->addColumnIfMissing('attempts', 'expires_at', fn (Blueprint $table) => $table->timestamp('expires_at')->nullable());
        $this->addColumnIfMissing('attempts', 'last_saved_at', fn (Blueprint $table) => $table->timestamp('last_saved_at')->nullable());
        $this->addColumnIfMissing('attempts', 'auto_submitted_at', fn (Blueprint $table) => $table->timestamp('auto_submitted_at')->nullable());
        $this->addColumnIfMissing('attempts', 'selected_for_result', fn (Blueprint $table) => $table->boolean('selected_for_result')->default(false));
        $this->addColumnIfMissing('attempts', 'item_order_snapshot', fn (Blueprint $table) => $table->json('item_order_snapshot')->nullable());

        if (DB::getDriverName() === 'pgsql' && Schema::hasColumn('attempts', 'status')) {
            DB::statement("ALTER TABLE attempts ADD CONSTRAINT attempts_status_check CHECK (status IN ('in_progress', 'submitted', 'auto_submitted', 'graded', 'expired', 'abandoned'))");
        }

        if (! Schema::hasTable('academic_nodes')) {
            Schema::create('academic_nodes', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('parent_id')->nullable();
                $table->string('level', 16);
                $table->string('title');
                $table->string('status', 16)->default('active');
                $table->timestamps();
                $table->index(['level', 'status']);
                $table->index('parent_id');
            });
            Schema::table('academic_nodes', function (Blueprint $table) {
                $table->foreign('parent_id')->references('id')->on('academic_nodes')->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('work_placements')) {
            Schema::create('work_placements', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->foreignUuid('academic_node_id')->constrained('academic_nodes')->cascadeOnDelete();
                $table->string('work_type', 16);
                $table->foreignUuid('assessment_id')->nullable()->constrained('assessments')->cascadeOnDelete();
                $table->foreignUuid('assignment_id')->nullable()->constrained('assignments')->cascadeOnDelete();
                $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
                $table->string('status', 16)->default('draft');
                $table->timestamps();
                $table->index(['academic_node_id', 'work_type']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('work_placements');
        Schema::dropIfExists('academic_nodes');
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE attempts DROP CONSTRAINT IF EXISTS attempts_status_check');
        }
        Schema::dropIfExists('audit_events');
        Schema::dropIfExists('mfa_challenges');
        if (Schema::hasColumn('users', 'mfa_secret')) {
            Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['mfa_secret', 'mfa_confirmed_at']));
        }
    }

    private function addColumnIfMissing(string $table, string $column, callable $definition): void
    {
        if (Schema::hasColumn($table, $column)) {
            return;
        }

        Schema::table($table, $definition);
    }
};
