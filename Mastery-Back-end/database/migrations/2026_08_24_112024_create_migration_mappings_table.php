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
        Schema::create('migration_mappings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('run_id')
                ->nullable()
                ->constrained('migration_runs')
                ->nullOnDelete();
            $table->string('entity_type');
            $table->string('external_id');
            $table->string('local_table');
            $table->string('local_id');
            $table->string('status')->default('active');
            $table->timestamps();
            $table->unique(['entity_type', 'external_id']);
            $table->index(['local_table', 'local_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('migration_mappings');
    }
};
