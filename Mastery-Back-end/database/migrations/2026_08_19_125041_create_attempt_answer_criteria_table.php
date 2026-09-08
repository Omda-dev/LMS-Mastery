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
        Schema::create('attempt_answer_criteria', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('attempt_answer_id')
                ->constrained('attempt_answers')
                ->cascadeOnDelete();

            $table->foreignUuid('rubric_criterion_id')
                ->constrained('rubric_criteria')
                ->restrictOnDelete();

            $table->decimal('marks_awarded', 8, 2);

            $table->text('comment')->nullable();

            $table->foreignId('graded_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamps();

            $table->unique([
                'attempt_answer_id',
                'rubric_criterion_id',
            ]);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('attempt_answer_criteria');
    }
};
