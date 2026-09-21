<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Gives a Smart Group practice exam its questions.
 *
 * The AI service posts an exam and its questions together, but the two were
 * stored apart: questions went into `questions`, and `smart_group_practice_exams`
 * recorded only that some exam id had been assigned to a group. Nothing joined
 * them, so an exam could be listed and never opened.
 *
 * A pivot rather than a column on either side: a question may be reused across
 * exams, and an exam needs its questions in a fixed order.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('smart_group_practice_exam_questions', function (Blueprint $table) {
            // Defaulted in the database, as smart_group_practice_exams does:
            // sync() writes pivot rows directly and never fills a key itself.
            $table->uuid('id')->primary()->default(\Illuminate\Support\Facades\DB::raw('gen_random_uuid()'));

            $table->foreignUuid('practice_exam_id')
                ->constrained('smart_group_practice_exams')
                ->cascadeOnDelete();

            $table->foreignUuid('question_id')
                ->constrained('questions')
                ->cascadeOnDelete();

            // The order the AI sent them in, so every student sits the same paper.
            $table->unsignedInteger('position')->default(0);

            $table->timestamps();

            $table->unique(['practice_exam_id', 'question_id']);
            $table->index(['practice_exam_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('smart_group_practice_exam_questions');
    }
};
