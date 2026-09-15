<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Durable state for background, batched Assessment Builder "Generate
     * with AI" (see AssessmentAiGenerationController / GenerateAssessmentAiBatchJob).
     * Deliberately holds only what cannot be recomputed — `remaining`/
     * `current batch size` are always derived live from
     * AssessmentGenerationGapService + AiGenerationQuotaService, never stored
     * here, so they can never go stale between reads.
     */
    public function up(): void
    {
        Schema::create('assessment_ai_generation_tasks', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('assessment_id')
                ->constrained('assessments')
                ->cascadeOnDelete();

            // The initiating user — background job authorization/quota-key
            // reads from this stored id, never from a request-time session
            // (see the job: there is no HTTP request by the time it runs).
            $table->foreignId('user_id')
                ->constrained('users')
                ->restrictOnDelete();

            $table->string('status')->default('queued');

            // Display baseline only (the live gap is always recomputed —
            // see AssessmentGenerationGapService).
            $table->unsignedInteger('initial_required')->default(0);
            // This task's OWN cumulative successful imports — deliberately
            // NOT "how much of the blueprint is now covered" (the bank is
            // shared across every generation source; see the audit).
            $table->unsignedInteger('generated_count')->default(0);
            // Bounded transient-failure retry counter (§12) — reset to 0 on
            // any successful batch.
            $table->unsignedTinyInteger('consecutive_failures')->default(0);

            $table->timestamp('next_batch_at')->nullable();
            $table->text('last_error')->nullable();

            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();

            $table->timestamps();

            $table->index(['assessment_id', 'status']);
            $table->index('status');
        });

        // Defense-in-depth ONLY — the authoritative guard against two active
        // tasks for the same assessment is the application-level
        // Cache::lock + transactional check in
        // AssessmentAiGenerationController::start(). Safe to add here
        // because this project runs exclusively on PostgreSQL (DB_CONNECTION
        // =pgsql in every environment; SystemHealthController already reads
        // Postgres-only catalogs elsewhere), which supports partial unique
        // indexes natively — no portability concern, and no invented
        // cross-database abstraction. A concurrent insert that violates this
        // surfaces as a raw constraint-violation exception, not the
        // friendly "here is the existing task" response the controller
        // normally returns — the lock is what makes that the common case.
        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX assessment_ai_generation_tasks_one_active_per_assessment
            ON assessment_ai_generation_tasks (assessment_id)
            WHERE status IN ('queued', 'running', 'waiting_for_quota')
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('assessment_ai_generation_tasks');
    }
};
