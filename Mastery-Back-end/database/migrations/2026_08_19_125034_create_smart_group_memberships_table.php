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
        Schema::create('smart_group_memberships', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('group_id')
                ->constrained('mastery_groups')
                ->cascadeOnDelete();

            $table->foreignUuid('student_id')
                ->constrained('students')
                ->cascadeOnDelete();

            $table->foreignUuid('evaluation_id')
                ->constrained('smart_group_evaluations')
                ->cascadeOnDelete();

            $table->timestamp('matched_at');

            $table->timestamps();

            $table->unique([
                'group_id',
                'student_id',
                'evaluation_id',
            ]);

            $table->index([
                'group_id',
                'student_id',
            ]);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('smart_group_memberships');
    }
};
