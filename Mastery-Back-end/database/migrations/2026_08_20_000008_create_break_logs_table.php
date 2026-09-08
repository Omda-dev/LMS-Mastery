<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE EXTENSION IF NOT EXISTS pgcrypto');

        Schema::create('break_logs', function (Blueprint $table) {
            $table->uuid('id')
                ->primary()
                ->default(DB::raw('gen_random_uuid()'));

            $table->text('student_id');
            $table->text('question');
            $table->text('result')->nullable();
            $table->text('context')->nullable();
            $table->text('refusal_category')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['student_id', 'created_at']);
            $table->index('refusal_category');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('break_logs');
    }
};