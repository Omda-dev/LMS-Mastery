<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mastery_scores', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('student_id')
                ->constrained('students')
                ->restrictOnDelete();

            $table->foreignUuid('topic_id')
                ->constrained('topics')
                ->restrictOnDelete();

            $table->decimal('score', 5, 2)
                ->default(0);

            $table->string('band')
                ->nullable();

            $table->decimal('confidence', 5, 4)
                ->nullable();

            $table->unsignedInteger('evidence_count')
                ->default(0);

            $table->timestamp('calculated_at')
                ->nullable();

            $table->timestamps();

            $table->unique([
                'student_id',
                'topic_id',
            ]);

            $table->index('topic_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mastery_scores');
    }
};
