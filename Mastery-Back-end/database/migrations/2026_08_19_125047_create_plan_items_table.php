<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plan_items', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('plan_id')
                ->constrained('revision_plans')
                ->cascadeOnDelete();

            $table->foreignUuid('topic_id')
                ->constrained('topics')
                ->cascadeOnDelete();

            $table->date('scheduled_date');

            $table->enum('status', [
                'pending',
                'in_progress',
                'completed',
                'skipped',
            ])->default('pending');

            $table->timestamps();

            $table->index([
                'plan_id',
                'scheduled_date',
            ]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plan_items');
    }
};