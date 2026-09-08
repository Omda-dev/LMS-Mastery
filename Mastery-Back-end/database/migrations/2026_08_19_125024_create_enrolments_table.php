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
        Schema::create('enrolments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('student_id')
                ->constrained('students')
                ->restrictOnDelete();
            $table->foreignUuid('crm_group_id')
                ->constrained('crm_groups')
                ->restrictOnDelete();
            $table->foreignUuid('round_id')
                ->nullable()
                ->constrained('rounds')
                ->nullOnDelete();
            $table->string('crm_external_id')->unique();
            $table->string('status')->default('active');
            $table->timestamp('enrolled_at')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->unique(['student_id', 'crm_group_id']);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('enrolments');
    }
};
