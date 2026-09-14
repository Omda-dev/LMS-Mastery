<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('smart_group_practice_exams', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(\Illuminate\Support\Facades\DB::raw('gen_random_uuid()'));
            $table->foreignUuid('group_id')->constrained('mastery_groups')->cascadeOnDelete();
            $table->text('source_assessment_id')->nullable();
            $table->text('practice_exam_id');
            $table->text('group_aim')->nullable();
            $table->string('status', 50)->default('assigned');
            $table->timestampTz('assigned_at')->useCurrent();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index(['group_id', 'practice_exam_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('smart_group_practice_exams');
    }
};
