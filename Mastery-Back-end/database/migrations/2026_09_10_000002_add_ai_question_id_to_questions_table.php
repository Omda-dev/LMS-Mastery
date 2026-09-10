<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Links a canonical Laravel question back to the AI Question Bank row it was
 * imported from.
 *
 *   - NULL            => authored in Laravel (no AI origin).
 *   - <question_bank.id> => imported from the AI Question Bank service.
 *
 * UNIQUE gives the import step idempotency: re-running an import for the same
 * generated question updates the existing row instead of creating a duplicate.
 *
 * `questions.source` (enum App\Enums\QuestionSource) already carries `ai` /
 * `ai_generated`; the import reuses that. No new source/origin column is added.
 *
 * Type: VARCHAR, because question_bank.id is a TEXT uuid string on the service side.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('questions', function (Blueprint $table) {
            $table->string('ai_question_id')->nullable();
            $table->unique('ai_question_id');
        });
    }

    public function down(): void
    {
        Schema::table('questions', function (Blueprint $table) {
            $table->dropUnique(['ai_question_id']);
            $table->dropColumn('ai_question_id');
        });
    }
};
