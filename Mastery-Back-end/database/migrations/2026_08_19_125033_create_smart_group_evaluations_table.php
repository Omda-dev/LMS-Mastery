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
        Schema::create('smart_group_evaluations', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('group_id')
                ->constrained('mastery_groups')
                ->cascadeOnDelete();

            $table->unsignedInteger('rule_version');

            $table->string('trigger');
            $table->string('status')->default('pending');

            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();

            $table->unsignedInteger('matched_count')->default(0);

            $table->timestamps();

            $table->index([
                'group_id',
                'status',
            ]);

            $table->index('started_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('smart_group_evaluations');
    }
};
