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
        Schema::create('smart_group_rules', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('group_id')
                ->constrained('mastery_groups')
                ->cascadeOnDelete();

            $table->unsignedInteger('version');

            $table->jsonb('rule_definition');

            $table->boolean('is_active')->default(true);

            $table->timestamps();

            $table->unique([
                'group_id',
                'version',
            ]);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('smart_group_rules');
    }
};
