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
        Schema::create('daily_plan_items', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(\Illuminate\Support\Facades\DB::raw('gen_random_uuid()'));
            $table->foreignUuid('plan_id')->constrained('daily_plans')->cascadeOnDelete();
            $table->foreignUuid('session_id')->nullable()->constrained('course_sessions')->nullOnDelete();
            $table->integer('module_id')->nullable();
            $table->date('scheduled_date');
            $table->string('activity_type', 50)->default('practice');
            $table->integer('priority')->nullable();
            $table->integer('estimated_minutes')->default(30);
            $table->string('status', 30)->default('pending');
            $table->text('skip_reason')->nullable();
            $table->date('shifted_to_date')->nullable();
            $table->boolean('is_pinned')->default(false);
            $table->foreignId('pinned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('pinned_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index(['plan_id', 'scheduled_date']);
            $table->index(['plan_id', 'status']);
            $table->index('session_id');
            $table->index('is_pinned');
        });

        if (\Illuminate\Support\Facades\DB::getDriverName() === 'pgsql') {
            \Illuminate\Support\Facades\DB::statement(
                'ALTER TABLE daily_plan_items ADD CONSTRAINT check_daily_plan_item_priority CHECK (priority IS NULL OR priority IN (0, 1, 2))'
            );
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('daily_plan_items');
    }
};
