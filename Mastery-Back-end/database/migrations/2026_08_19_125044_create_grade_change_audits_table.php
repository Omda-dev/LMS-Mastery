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
        Schema::create('grade_change_audits', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('attempt_id')
                ->constrained('attempts')
                ->restrictOnDelete();

            $table->foreignUuid('attempt_answer_id')
                ->nullable()
                ->constrained('attempt_answers')
                ->nullOnDelete();

            $table->jsonb('old_value');

            $table->jsonb('new_value');

            $table->foreignId('actor_id')
                ->constrained('users')
                ->restrictOnDelete();

            $table->text('reason');

            $table->timestamps();

            $table->index([
                'attempt_id',
                'created_at',
            ]);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('grade_change_audits');
    }
};
