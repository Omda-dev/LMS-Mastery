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
        Schema::create('instructor_scopes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('instructor_id')
                ->constrained('users')
                ->cascadeOnDelete();
            $table->foreignUuid('course_id')
                ->nullable()
                ->constrained('courses')
                ->cascadeOnDelete();
            $table->foreignUuid('crm_group_id')
                ->nullable()
                ->constrained('crm_groups')
                ->cascadeOnDelete();
            $table->unique(['instructor_id', 'course_id', 'crm_group_id']);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('instructor_scopes');
    }
};
