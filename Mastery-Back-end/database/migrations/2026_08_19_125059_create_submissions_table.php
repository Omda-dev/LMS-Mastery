<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('submissions', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('assignment_id')
                ->constrained('assignments')
                ->cascadeOnDelete();

            $table->foreignUuid('student_id')
                ->constrained('students')
                ->cascadeOnDelete();

            $table->enum('status', [
                'draft',
                'submitted',
                'graded',
                'returned',
            ])->default('draft');

            $table->text('content')->nullable();

            $table->decimal('grade', 5, 2)->nullable();
            $table->text('feedback')->nullable();

            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('graded_at')->nullable();

            $table->timestamps();

            $table->index([
                'student_id',
                'assignment_id',
            ]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('submissions');
    }
};