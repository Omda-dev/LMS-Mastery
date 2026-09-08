<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assistant_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('student_id')
                ->constrained('students')
                ->cascadeOnDelete();

            $table->boolean('cited')->default(false);

            $table->unsignedInteger('latency_ms')->nullable();

            $table->timestamps();

            $table->index([
                'student_id',
                'created_at',
            ]);

            $table->index('cited');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_logs');
    }
};