<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attempt_answers', function (Blueprint $table) {
            $table->uuid('form_item_id')->nullable()->change();
            $table->uuid('question_version_id')->nullable()->change();
            if (! Schema::hasColumn('attempt_answers', 'assessment_form_question_id')) {
                $table->foreignUuid('assessment_form_question_id')->nullable()
                    ->constrained('assessment_form_questions')->restrictOnDelete();
                $table->unique(['attempt_id', 'assessment_form_question_id'], 'attempt_answers_attempt_form_question_unique');
            }
        });
    }

    public function down(): void
    {
        Schema::table('attempt_answers', function (Blueprint $table) {
            if (Schema::hasColumn('attempt_answers', 'assessment_form_question_id')) {
                $table->dropUnique('attempt_answers_attempt_form_question_unique');
                $table->dropConstrainedForeignId('assessment_form_question_id');
            }
        });
    }
};
