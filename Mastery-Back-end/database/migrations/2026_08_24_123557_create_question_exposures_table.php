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
        Schema::create('question_exposures', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('question_id')
                ->constrained('questions')
                ->cascadeOnDelete();

            $table->uuid('delivery_scope_id')->nullable();

            $table->foreignUuid('student_id')
                ->nullable()
                ->constrained('students')
                ->nullOnDelete();

            $table->timestamp('used_at');

            $table->timestamps();

            $table->index([
                'question_id',
                'student_id',
            ]);

            $table->index('used_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('question_exposures');
    }
};
