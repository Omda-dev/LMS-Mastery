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
        Schema::create('migration_conflicts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('run_id')
                ->nullable()
                ->constrained('migration_runs')
                ->nullOnDelete();
            $table->foreignId('mapping_id')
                ->nullable()
                ->constrained('migration_mappings')
                ->nullOnDelete();
            $table->string('entity_type');
            $table->string('external_id');
            $table->string('status')->default('unresolved');
            $table->jsonb('source_value')->nullable();
            $table->jsonb('local_value')->nullable();
            $table->text('reason');
            $table->text('resolution')->nullable();
            $table->timestamps();
            $table->index(['entity_type', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('migration_conflicts');
    }
};
