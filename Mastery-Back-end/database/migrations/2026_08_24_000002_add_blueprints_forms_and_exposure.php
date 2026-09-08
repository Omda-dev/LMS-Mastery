<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE assessments DROP CONSTRAINT IF EXISTS assessments_type_check');
            DB::statement('ALTER TABLE assessments DROP CONSTRAINT IF EXISTS assessments_result_selection_check');
            DB::statement('ALTER TABLE assessments DROP CONSTRAINT IF EXISTS assessments_release_mode_check');
        } elseif (Schema::hasColumn('assessments', 'type')) {
            Schema::table('assessments', fn (Blueprint $table) => $table->string('type')->change());
        }

        DB::table('assessments')->where('type', 'quiz')->update(['type' => 'session_quiz']);
        DB::table('assessments')->whereIn('type', ['exam', 'practical_test', 'midterm', 'coding_assessment'])->update(['type' => 'course_exam']);
        DB::table('assessments')->where('type', 'final')->update(['type' => 'diploma_final_exam']);

        $this->addColumnIfMissing('assessments', 'personalization_enabled', fn (Blueprint $table) => $table->boolean('personalization_enabled')->default(false));
        $this->addColumnIfMissing('assessments', 'form_count', fn (Blueprint $table) => $table->unsignedSmallInteger('form_count')->default(1));
        $this->addColumnIfMissing('assessments', 'randomize_item_order', fn (Blueprint $table) => $table->boolean('randomize_item_order')->default(false));
        $this->addColumnIfMissing('assessments', 'randomize_option_order', fn (Blueprint $table) => $table->boolean('randomize_option_order')->default(false));
        $this->addColumnIfMissing('assessments', 'duration_minutes', fn (Blueprint $table) => $table->unsignedSmallInteger('duration_minutes')->nullable());
        $this->addColumnIfMissing('assessments', 'attempt_limit', fn (Blueprint $table) => $table->unsignedSmallInteger('attempt_limit')->default(1));
        $this->addColumnIfMissing('assessments', 'result_selection_rule', fn (Blueprint $table) => $table->string('result_selection_rule', 16)->default('highest'));
        $this->addColumnIfMissing('assessments', 'result_release_mode', fn (Blueprint $table) => $table->string('result_release_mode', 24)->default('manual'));

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE assessments ADD CONSTRAINT assessments_type_check CHECK (type IN ('diagnostic', 'practice', 'graded', 'diagnostic_placement', 'practice_quiz', 'session_quiz', 'course_exam', 'diploma_final_exam'))");
            DB::statement("ALTER TABLE assessments ADD CONSTRAINT assessments_result_selection_check CHECK (result_selection_rule IN ('highest', 'latest', 'first'))");
            DB::statement("ALTER TABLE assessments ADD CONSTRAINT assessments_release_mode_check CHECK (result_release_mode IN ('manual', 'immediate', 'scheduled'))");
        }

        if (! Schema::hasTable('assessment_blueprints')) {
            Schema::create('assessment_blueprints', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->foreignUuid('assessment_id')->unique()->constrained('assessments')->cascadeOnDelete();
                $table->decimal('total_marks', 8, 2);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('assessment_blueprint_rows')) {
            Schema::create('assessment_blueprint_rows', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->foreignUuid('blueprint_id')->constrained('assessment_blueprints')->cascadeOnDelete();
                $table->foreignUuid('topic_id')->constrained('topics')->restrictOnDelete();
                $table->decimal('weight_percentage', 5, 2);
                $table->unsignedSmallInteger('easy_count')->default(0);
                $table->unsignedSmallInteger('medium_count')->default(0);
                $table->unsignedSmallInteger('hard_count')->default(0);
                $table->timestamps();
                $table->unique(['blueprint_id', 'topic_id']);
            });
        }

        if (! Schema::hasTable('assessment_blueprint_type_counts')) {
            Schema::create('assessment_blueprint_type_counts', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->foreignUuid('blueprint_id')->constrained('assessment_blueprints')->cascadeOnDelete();
                $table->string('question_type', 32);
                $table->unsignedSmallInteger('item_count');
                $table->timestamps();
                $table->unique(['blueprint_id', 'question_type']);
            });
        }

        if (! Schema::hasTable('assessment_delivery_scopes')) {
            Schema::create('assessment_delivery_scopes', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->foreignUuid('assessment_id')->constrained('assessments')->cascadeOnDelete();
                $table->string('audience_key');
                $table->timestamps();
                $table->unique(['assessment_id', 'audience_key']);
            });
        }

        if (! Schema::hasTable('assessment_forms')) {
            Schema::create('assessment_forms', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->foreignUuid('assessment_id')->constrained('assessments')->cascadeOnDelete();
                $table->foreignUuid('delivery_scope_id')->nullable()->constrained('assessment_delivery_scopes')->cascadeOnDelete();
                $table->unsignedInteger('form_index')->nullable();
                $table->string('version', 32);
                $table->string('deterministic_seed')->nullable();
                $table->unsignedBigInteger('seed')->nullable();
                $table->string('status', 16)->default('ready');
                $table->timestamps();
            });
        } else {
            $this->addColumnIfMissing('assessment_forms', 'delivery_scope_id', function (Blueprint $table) {
                $table->foreignUuid('delivery_scope_id')->nullable()->constrained('assessment_delivery_scopes')->nullOnDelete();
            });
            $this->addColumnIfMissing('assessment_forms', 'seed', fn (Blueprint $table) => $table->unsignedBigInteger('seed')->nullable());
            $this->addColumnIfMissing('assessment_forms', 'status', fn (Blueprint $table) => $table->string('status', 16)->default('ready'));
            $this->addColumnIfMissing('assessment_forms', 'deterministic_seed', fn (Blueprint $table) => $table->string('deterministic_seed')->nullable());
            $this->addColumnIfMissing('assessment_forms', 'form_index', fn (Blueprint $table) => $table->unsignedInteger('form_index')->nullable());
        }

        if (! Schema::hasTable('assessment_form_questions')) {
            Schema::create('assessment_form_questions', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->foreignUuid('form_id')->constrained('assessment_forms')->cascadeOnDelete();
                $table->foreignUuid('question_id')->constrained('questions')->restrictOnDelete();
                $table->unsignedSmallInteger('position');
                $table->json('option_order')->nullable();
                $table->json('question_snapshot');
                $table->decimal('points', 6, 2);
                $table->timestamps();
                $table->unique(['form_id', 'question_id']);
                $table->unique(['form_id', 'position']);
            });
        }

        if (! Schema::hasTable('assembly_runs')) {
            Schema::create('assembly_runs', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->foreignUuid('assessment_id')->constrained('assessments')->cascadeOnDelete();
                $table->foreignUuid('delivery_scope_id')->nullable()->constrained('assessment_delivery_scopes')->cascadeOnDelete();
                $table->foreignId('started_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->string('deterministic_seed')->nullable();
                $table->unsignedBigInteger('seed')->nullable();
                $table->unsignedSmallInteger('requested_forms')->nullable();
                $table->string('status', 16);
                $table->json('failure_details')->nullable();
                $table->jsonb('validation_result')->nullable();
                $table->timestamps();
            });
        } else {
            $this->addColumnIfMissing('assembly_runs', 'started_by', function (Blueprint $table) {
                $table->foreignId('started_by')->nullable()->constrained('users')->nullOnDelete();
            });
            $this->addColumnIfMissing('assembly_runs', 'seed', fn (Blueprint $table) => $table->unsignedBigInteger('seed')->nullable());
            $this->addColumnIfMissing('assembly_runs', 'requested_forms', fn (Blueprint $table) => $table->unsignedSmallInteger('requested_forms')->nullable());
            $this->addColumnIfMissing('assembly_runs', 'failure_details', fn (Blueprint $table) => $table->json('failure_details')->nullable());
        }

        if (! Schema::hasTable('item_exposures')) {
            Schema::create('item_exposures', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->foreignUuid('delivery_scope_id')->constrained('assessment_delivery_scopes')->cascadeOnDelete();
                $table->foreignUuid('question_id')->constrained('questions')->restrictOnDelete();
                $table->foreignUuid('form_id')->constrained('assessment_forms')->cascadeOnDelete();
                $table->timestamp('exposed_at');
                $table->timestamps();
                $table->index(['delivery_scope_id', 'question_id', 'exposed_at']);
            });
        }

        $this->addColumnIfMissing('attempts', 'assessment_form_id', function (Blueprint $table) {
            $table->foreignUuid('assessment_form_id')->nullable()->constrained('assessment_forms')->restrictOnDelete();
        });
        $this->addColumnIfMissing('attempts', 'form_version', fn (Blueprint $table) => $table->string('form_version', 32)->nullable());
    }

    public function down(): void
    {
        if (Schema::hasColumn('attempts', 'assessment_form_id')) {
            Schema::table('attempts', function (Blueprint $table) {
                $table->dropConstrainedForeignId('assessment_form_id');
            });
        }
        if (Schema::hasColumn('attempts', 'form_version')) {
            Schema::table('attempts', fn (Blueprint $table) => $table->dropColumn('form_version'));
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
