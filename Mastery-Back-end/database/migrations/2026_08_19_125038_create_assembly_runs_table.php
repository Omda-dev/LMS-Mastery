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
        Schema::create('assembly_runs', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('assessment_id')
                ->constrained('assessments')
                ->cascadeOnDelete();

            $table->uuid('delivery_scope_id')->nullable();

            $table->string('deterministic_seed')->nullable();
            $table->unsignedBigInteger('seed')->nullable();
            $table->foreignId('started_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->unsignedSmallInteger('requested_forms')->nullable();

            $table->string('status');

            $table->jsonb('validation_result')->nullable();
            $table->json('failure_details')->nullable();

            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('assembly_runs');
    }
};
