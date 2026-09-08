<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mastery_score_snapshots', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('mastery_score_id')
                ->constrained('mastery_scores')
                ->cascadeOnDelete();

            $table->decimal('score', 5, 2)->default(0);
            $table->string('band')->nullable();
            $table->unsignedInteger('evidence_count')->default(0);
            $table->date('captured_at');

            $table->timestamps();

            $table->unique(['mastery_score_id', 'captured_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mastery_score_snapshots');
    }
};
