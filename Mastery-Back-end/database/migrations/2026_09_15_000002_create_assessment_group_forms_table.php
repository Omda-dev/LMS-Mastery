<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Group -> Form assignment ("Full Stack Group 1" -> "Form A"). One row
     * per (assessment, group) AND one row per (assessment, form) — both
     * unique — so within one assessment a group has exactly one form and a
     * form belongs to exactly one group (never shared). FK cascade on
     * assessment_form_id: when DeterministicAssemblyService::assemble()
     * genuinely regenerates a form set, the old AssessmentForm rows are
     * deleted, and this table's stale mappings disappear automatically with
     * them rather than silently pointing at a form that no longer exists —
     * the Academic Admin/Instructor must re-map the new forms afterward.
     * FK cascade on group_id: if a group is ever deleted, its mapping goes
     * with it (mirrors assessment_group's own cascadeOnDelete on group_id).
     */
    public function up(): void
    {
        Schema::create('assessment_group_forms', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('assessment_id')
                ->constrained('assessments')
                ->cascadeOnDelete();

            $table->foreignUuid('group_id')
                ->constrained('groups')
                ->cascadeOnDelete();

            $table->foreignUuid('assessment_form_id')
                ->constrained('assessment_forms')
                ->cascadeOnDelete();

            $table->timestamps();

            $table->unique(['assessment_id', 'group_id']);
            $table->unique(['assessment_id', 'assessment_form_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assessment_group_forms');
    }
};
