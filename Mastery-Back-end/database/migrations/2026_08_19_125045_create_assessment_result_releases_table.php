<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assessment_result_releases', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('assessment_id')
                ->constrained('assessments')
                ->restrictOnDelete();

            $table->foreignUuid('attempt_id')
                ->constrained('attempts')
                ->restrictOnDelete();

            $table->string('release_mode');

            $table->string('status')
                ->default('pending');

            $table->timestamp('scheduled_at')
                ->nullable();

            $table->foreignId('released_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamp('released_at')
                ->nullable();

            $table->timestamps();

            $table->unique('attempt_id');

            $table->index([
                'assessment_id',
                'status',
            ]);

            $table->index('scheduled_at');

            $table->index('released_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assessment_result_releases');
    }
};