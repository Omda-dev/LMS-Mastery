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
Schema::create('rubric_criteria', function (Blueprint $table) {
    $table->uuid('id')->primary();

    $table->foreignUuid('rubric_id')
        ->constrained('rubrics')
        ->cascadeOnDelete();

    $table->string('name');

    $table->text('description')->nullable();

    $table->decimal('max_marks', 8, 2);

    $table->decimal('weight', 8, 4)->nullable();

    $table->unsignedInteger('position');

    $table->timestamps();

    $table->unique([
        'rubric_id',
        'position',
    ]);
});
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('rubric_criteria');
    }
};
