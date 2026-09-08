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
        Schema::create('blueprint_topic_rules', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('blueprint_id')
                ->constrained('blueprints')
                ->cascadeOnDelete();

            $table->foreignUuid('topic_id')
                ->constrained('topics')
                ->restrictOnDelete();

            $table->decimal('weight', 8, 4)->nullable();

            $table->unsignedInteger('question_count')->default(0);

            $table->timestamps();

            $table->unique([
                'blueprint_id',
                'topic_id',
            ]);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('blueprint_topic_rules');
    }
};
