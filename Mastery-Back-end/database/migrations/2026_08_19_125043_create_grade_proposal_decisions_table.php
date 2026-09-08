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
        Schema::create('grade_proposal_decisions', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('proposal_id')
                ->constrained('grade_proposals')
                ->cascadeOnDelete();

            $table->string('decision');

            $table->decimal('final_marks', 8, 2)->nullable();

            $table->decimal('adjustment', 8, 2)->nullable();

            $table->foreignId('decided_by')
                ->constrained('users')
                ->restrictOnDelete();

            $table->timestamp('decided_at');

            $table->text('reason')->nullable();

            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('grade_proposal_decisions');
    }
};
