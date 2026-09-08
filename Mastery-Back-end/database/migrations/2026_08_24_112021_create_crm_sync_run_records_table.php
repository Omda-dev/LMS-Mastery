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
        Schema::create('crm_sync_run_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('run_id')
                ->constrained('crm_sync_runs')
                ->cascadeOnDelete();
            $table->string('entity_type');
            $table->string('external_id');
            $table->string('action');
            $table->string('status');
            $table->jsonb('payload')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();
            $table->index(['run_id', 'status']);
            $table->unique(['entity_type', 'external_id', 'run_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('crm_sync_run_records');
    }
};
