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
        Schema::create('material_chunks', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('material_id')
                ->constrained('materials')
                ->cascadeOnDelete();

            $table->unsignedInteger('chunk_index');
            $table->text('content');

            $table->jsonb('metadata')->nullable();

            $table->timestamps();

            $table->unique([
                'material_id',
                'chunk_index',
            ]);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('material_chunks');
    }
};
