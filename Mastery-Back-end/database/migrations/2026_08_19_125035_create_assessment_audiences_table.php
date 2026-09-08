<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('assessment_audiences', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('assessment_id')
                ->constrained('assessments')
                ->cascadeOnDelete();

            $table->foreignUuid('crm_group_id')
                ->nullable()
                ->constrained('crm_groups')
                ->restrictOnDelete();

            $table->foreignUuid('mastery_group_id')
                ->nullable()
                ->constrained('mastery_groups')
                ->restrictOnDelete();

            $table->string('audience_type');

            $table->timestamps();

            $table->index([
                'assessment_id',
                'audience_type',
            ]);
        });

        DB::statement(
            'ALTER TABLE assessment_audiences ADD CONSTRAINT assessment_audiences_one_target CHECK ((crm_group_id IS NOT NULL AND mastery_group_id IS NULL) OR (crm_group_id IS NULL AND mastery_group_id IS NOT NULL))'
        );
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('assessment_audiences');
    }
};
