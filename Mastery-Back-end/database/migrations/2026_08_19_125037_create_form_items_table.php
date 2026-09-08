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
        Schema::create('form_items', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('form_id')
                ->constrained('assessment_forms')
                ->cascadeOnDelete();

            $table->foreignUuid('question_version_id')
                ->constrained('question_versions')
                ->restrictOnDelete();

            $table->unsignedInteger('position');

            $table->string('option_order_seed')->nullable();

            $table->timestamps();

            $table->unique([
                'form_id',
                'position',
            ]);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('form_items');
    }
};
