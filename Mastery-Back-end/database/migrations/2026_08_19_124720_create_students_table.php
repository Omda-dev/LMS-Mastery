<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('students', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignId('user_id')
                ->unique()
                ->constrained('users')
                ->cascadeOnDelete();

            $table->string('external_id')->unique();
            $table->string('full_name');

            $table->enum('status', [
                'active',
                'inactive',
                'suspended',
                'graduated',
            ])->default('active');

            $table->json('available_study_days')->nullable();
            $table->unsignedInteger('available_minutes_per_day')->default(120);

            $table->timestamps();

            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('students');
    }
};