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
        Schema::create('crm_groups', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('course_id')
                ->constrained('courses')
                ->restrictOnDelete();
            $table->foreignUuid('round_id')
                ->nullable()
                ->constrained('rounds')
                ->nullOnDelete();
            $table->string('crm_external_id')->unique();
            $table->string('name');
            $table->string('status')->default('active');
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_synced_at')->nullable();
            $table->index(['course_id', 'is_active']);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('crm_groups');
    }
};
