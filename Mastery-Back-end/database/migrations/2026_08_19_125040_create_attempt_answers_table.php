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
        Schema::create('attempt_answers', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('attempt_id')
                ->constrained('attempts')
                ->cascadeOnDelete();

            $table->foreignUuid('form_item_id')
                ->constrained('form_items')
                ->restrictOnDelete();

            $table->foreignUuid('question_version_id')
                ->constrained('question_versions')
                ->restrictOnDelete();

            $table->jsonb('answer')->nullable();

            $table->string('grading_status')
                ->default('pending');

            $table->string('grading_source')->nullable();

            $table->decimal('marks_awarded', 8, 2)->nullable();

            $table->timestamp('graded_at')->nullable();

            $table->foreignId('graded_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->text('feedback')->nullable();

            $table->timestamps();

            $table->unique([
                'attempt_id',
                'form_item_id',
            ]);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('attempt_answers');
    }
};
