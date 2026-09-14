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
            $table->date('scheduled_date');
            $table->integer('module_id');
            $table->string('activity_type', 50);
            $table->integer('duration_minutes')->default(30);
            $table->integer('priority')->default(1);
            $table->text('reason');
            $table->text('source_exam_id')->nullable();
            $table->text('generated_practice_exam_id')->nullable();
            $table->string('status', 30)->default('pending');
            $table->timestampTz('completed_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index(['plan_id', 'scheduled_date']);
            $table->index('module_id');
        });

        if (\Illuminate\Support\Facades\DB::getDriverName() === 'pgsql') {
            \Illuminate\Support\Facades\DB::statement(
                'ALTER TABLE daily_plan_items ADD CONSTRAINT check_daily_plan_item_priority CHECK (priority BETWEEN 1 AND 4)'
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
