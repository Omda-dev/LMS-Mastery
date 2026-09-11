<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('student_session_progress', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('student_id');
            $table->uuid('group_id');
            $table->uuid('course_session_id');
            $table->string('status')->default('available');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->integer('last_watched_position')->default(0);
            $table->timestamp('last_watched_at')->nullable();
            $table->timestamps();

            $table->foreign('student_id')
                ->references('id')
                ->on('students')
                ->onDelete('cascade');

            $table->foreign('group_id')
                ->references('id')
                ->on('groups')
                ->onDelete('cascade');

            $table->foreign('course_session_id')
                ->references('id')
                ->on('course_sessions')
                ->onDelete('cascade');

            $table->unique(['student_id', 'group_id', 'course_session_id'], 'student_group_session_unique');
            $table->index(['student_id', 'group_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_session_progress');
    }
};
