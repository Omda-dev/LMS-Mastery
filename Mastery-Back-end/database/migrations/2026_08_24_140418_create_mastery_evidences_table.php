<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mastery_evidences', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('student_id')
                ->constrained('students')
                ->restrictOnDelete();

            $table->foreignUuid('topic_id')
                ->constrained('topics')
                ->restrictOnDelete();

            $table->foreignUuid('mastery_score_id')
                ->nullable()
                ->constrained('mastery_scores')
                ->nullOnDelete();

            $table->foreignUuid('attempt_answer_id')
                ->nullable()
                ->constrained('attempt_answers')
                ->nullOnDelete();

            $table->decimal('raw_score', 8, 4);

            $table->decimal('difficulty_weight', 8, 4)
                ->default(1);

            $table->decimal('recency_weight', 8, 4)
                ->default(1);

            $table->decimal('observation_weight', 8, 4)
                ->default(1);

            $table->decimal('contribution_weight', 8, 4)
                ->default(1);

            $table->timestamp('observed_at');

            $table->timestamps();

            $table->unique([
                'attempt_answer_id',
                'topic_id',
            ]);

            $table->index([
                'student_id',
                'topic_id',
            ]);

            $table->index('observed_at');

            $table->index('mastery_score_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mastery_evidences');
    }
};
