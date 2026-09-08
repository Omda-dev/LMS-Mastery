<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('work_placements')) {
            return;
        }

        Schema::create('work_placements', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('academic_node_id')->constrained('academic_nodes')->cascadeOnDelete();
            $table->string('work_type', 16);
            $table->foreignUuid('assessment_id')->nullable()->constrained('assessments')->cascadeOnDelete();
            $table->foreignUuid('assignment_id')->nullable()->constrained('assignments')->cascadeOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->string('status', 16)->default('draft');
            $table->timestamps();
            $table->index(['academic_node_id', 'work_type']);
        });
    }

    public function down(): void
    {
        // The table may predate this reconstructed migration; never remove it implicitly.
    }
};
