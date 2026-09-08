<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('questions', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignId('created_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->foreignUuid('topic_id')
                ->nullable()
                ->constrained('topics')
                ->nullOnDelete();

            $table->foreignUuid('brief_id')
                ->nullable()
                ->constrained('generation_briefs')
                ->nullOnDelete();

            $table->string('type')->nullable();
            $table->text('content')->nullable();
            $table->json('options')->nullable();
            $table->json('correct_answer')->nullable();

            $table->string('source')->nullable();
            $table->string('status')->default('draft');
            $table->string('difficulty')->nullable();

            $table->decimal('mark', 8, 2)->default(1);
            $table->decimal('default_points', 6, 2)->nullable();

            $table->string('language', 10)->nullable()->default('en');
            $table->text('generation_brief')->nullable();
            $table->text('explanation')->nullable();

            $table->foreignId('reviewed_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('rejection_reason')->nullable();

            $table->timestamps();

            $table->index([
                'topic_id',
                'status',
            ]);
            $table->index(['difficulty', 'status']);
            $table->index(['source', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('questions');
    }
};
