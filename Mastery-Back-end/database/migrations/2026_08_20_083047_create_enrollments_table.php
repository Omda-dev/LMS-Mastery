<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('enrollments', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('student_id')
                ->constrained('students')
                ->cascadeOnDelete();

            $table->foreignUuid('group_id')
                ->constrained('groups')
                ->cascadeOnDelete();

            $table->enum('status', [
                'active',
                'completed',
                'dropped',
                'transferred',
            ])->default('active');

            $table->timestamp('enrolled_at')->nullable();
            $table->timestamp('completed_at')->nullable();

            $table->timestamps();

            $table->unique([
                'student_id',
                'group_id',
            ]);

            $table->index([
                'student_id',
                'status',
            ]);

            $table->index([
                'group_id',
                'status',
            ]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('enrollments');
    }
};