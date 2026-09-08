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
        Schema::create('grade_proposals', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('attempt_answer_id')
                ->constrained('attempt_answers')
                ->cascadeOnDelete();

            $table->string('model_version')->nullable();

            $table->decimal('proposed_marks', 8, 2)->nullable();

            $table->decimal('confidence', 8, 6)->nullable();

            $table->text('justification')->nullable();

            $table->string('status')->default('pending');

            $table->timestamps();

            $table->index([
                'attempt_answer_id',
                'status',
            ]);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('grade_proposals');
    }
};
