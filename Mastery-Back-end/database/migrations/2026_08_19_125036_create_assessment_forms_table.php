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
        Schema::create('assessment_forms', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('assessment_id')
                ->constrained('assessments')
                ->cascadeOnDelete();

            $table->unsignedInteger('form_index')->nullable();

            $table->string('version');

            $table->string('deterministic_seed')->nullable();
            $table->unsignedBigInteger('seed')->nullable();
            $table->string('status', 16)->default('ready');

            $table->timestamps();

            $table->index([
                'assessment_id',
                'form_index',
            ]);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('assessment_forms');
    }
};
