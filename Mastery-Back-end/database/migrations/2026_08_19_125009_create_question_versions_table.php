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
        Schema::create('question_versions', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('question_id')
                ->constrained('questions')
                ->cascadeOnDelete();

            $table->unsignedInteger('version');

            $table->string('type');

            $table->jsonb('answer_key')->nullable();

            $table->foreignUuid('rubric_id')
                ->nullable()
                ->constrained('rubrics')
                ->nullOnDelete();

            $table->jsonb('configuration')->nullable();

            $table->string('provenance_hash')->nullable();

            $table->timestamps();

            $table->unique([
                'question_id',
                'version',
            ]);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('question_versions');
    }
};
