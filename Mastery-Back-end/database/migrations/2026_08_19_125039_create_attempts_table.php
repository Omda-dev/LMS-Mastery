<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attempts', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('assessment_id')
                ->constrained('assessments')
                ->restrictOnDelete();

            $table->foreignUuid('form_id')
                ->constrained('assessment_forms')
                ->restrictOnDelete();

            $table->foreignUuid('student_id')
                ->constrained('students')
                ->restrictOnDelete();

            $table->timestamp('started_at');

            $table->timestamp('expires_at')->nullable();

            $table->timestamp('submitted_at')->nullable();

            $table->string('state')->default('in_progress');

            $table->decimal('score', 8, 2)->nullable();

            $table->string('result_status')
                ->default('awaiting_grading');

            $table->string('result_selection')
                ->nullable();

            $table->timestamp('released_at')->nullable();

            $table->unsignedSmallInteger('attempt_number')->default(1);
            $table->timestamp('last_saved_at')->nullable();
            $table->timestamp('auto_submitted_at')->nullable();
            $table->boolean('selected_for_result')->default(false);
            $table->json('item_order_snapshot')->nullable();
            $table->string('form_version', 32)->nullable();
            $table->timestamp('graded_at')->nullable();

            $table->timestamps();

            $table->index([
                'student_id',
                'assessment_id',
            ]);

            $table->index([
                'state',
                'result_status',
            ]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attempts');
    }
};
