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
        Schema::create('blueprint_type_rules', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('blueprint_id')
                ->constrained('blueprints')
                ->cascadeOnDelete();

            $table->string('question_type');

            $table->unsignedInteger('question_count');

            $table->timestamps();

            $table->unique([
                'blueprint_id',
                'question_type',
            ]);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('blueprint_type_rules');
    }
};
