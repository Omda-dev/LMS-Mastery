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
        Schema::create('session_topics', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('course_session_id')
                ->constrained('course_sessions')
                ->cascadeOnDelete();

            $table->foreignUuid('topic_id')
                ->constrained('topics')
                ->restrictOnDelete();

            $table->decimal('weight', 8, 4)->nullable();

            $table->timestamps();

            $table->unique([
                'course_session_id',
                'topic_id',
            ]);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('session_topics');
    }
};
