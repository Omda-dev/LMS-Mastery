<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assignment_targets', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('assignment_id')
                ->constrained('assignments')
                ->cascadeOnDelete();

            $table->uuidMorphs('target');

            $table->timestamps();

            $table->unique([
                'assignment_id',
                'target_type',
                'target_id',
            ]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assignment_targets');
    }
};