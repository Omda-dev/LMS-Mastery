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
        Schema::create('mastery_groups', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->string('name');
            $table->string('type');
            $table->string('purpose')->nullable();

            $table->foreignId('created_by')
                ->constrained('users')
                ->restrictOnDelete();

            $table->foreignUuid('delivery_scope_id')
                ->nullable()
                ->constrained('instructor_scopes')
                ->nullOnDelete();

            $table->string('status')->default('active');

            $table->timestamps();

            $table->index([
                'type',
                'status',
            ]);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('mastery_groups');
    }
};
