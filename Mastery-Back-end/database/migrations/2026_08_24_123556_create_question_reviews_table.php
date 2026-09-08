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
        Schema::create('question_reviews', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('question_id')
                ->constrained('questions')
                ->cascadeOnDelete();

            $table->foreignId('reviewer_id')
                ->constrained('users')
                ->restrictOnDelete();

            $table->string('action');

            $table->string('from_status')->nullable();

            $table->string('to_status');

            $table->text('comment')->nullable();

            $table->timestamp('reviewed_at');

            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('question_reviews');
    }
};
