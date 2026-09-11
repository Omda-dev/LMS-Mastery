<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('learning_checkpoints', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('course_id')->nullable();
            $table->uuid('academic_node_id')->nullable();
            $table->uuid('trigger_session_id');
            $table->uuid('unlocks_session_id')->nullable();
            $table->uuid('assessment_id');
            $table->string('title')->nullable();
            $table->boolean('is_required')->default(true);
            $table->decimal('pass_percentage', 5, 2)->default(70.00);
            $table->timestamps();

            $table->foreign('course_id')
                ->references('id')
                ->on('courses')
                ->onDelete('cascade');

            $table->foreign('trigger_session_id')
                ->references('id')
                ->on('course_sessions')
                ->onDelete('cascade');

            $table->foreign('unlocks_session_id')
                ->references('id')
                ->on('course_sessions')
                ->onDelete('set null');

            $table->foreign('assessment_id')
                ->references('id')
                ->on('assessments')
                ->onDelete('cascade');

            $table->index('trigger_session_id');
            $table->index('assessment_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('learning_checkpoints');
    }
};
