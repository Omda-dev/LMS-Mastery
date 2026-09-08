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
        Schema::create('question_options', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('question_version_id')
                ->constrained('question_versions')
                ->cascadeOnDelete();

            $table->text('value');

            $table->boolean('is_correct')->default(false);

            $table->unsignedInteger('position');

            $table->timestamps();

            $table->unique([
                'question_version_id',
                'position',
            ]);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('question_options');
    }
};
