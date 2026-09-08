<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assessments', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignId('created_by')
                ->constrained('users')
                ->restrictOnDelete();

            $table->foreignUuid('blueprint_id')
                ->nullable()
                ->constrained('blueprints')
                ->nullOnDelete();

            $table->string('title');

            $table->string('type');

            $table->string('status')->default('draft');

            $table->boolean('is_graded')->default(false);

            $table->string('release_mode')->nullable();

            $table->timestamp('scheduled_release_at')->nullable();

            $table->unsignedInteger('max_attempts')->default(1);

            $table->string('result_selection')->default('latest');

            $table->timestamp('due_at')->nullable();
            $table->boolean('personalization_enabled')->default(false);
            $table->unsignedSmallInteger('form_count')->default(1);
            $table->boolean('randomize_item_order')->default(false);
            $table->boolean('randomize_option_order')->default(false);
            $table->unsignedSmallInteger('duration_minutes')->nullable();
            $table->unsignedSmallInteger('attempt_limit')->default(1);
            $table->string('result_selection_rule', 16)->default('highest');
            $table->string('result_release_mode', 24)->default('manual');

            $table->timestamps();

            $table->index([
                'status',
                'type',
            ]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assessments');
    }
};
