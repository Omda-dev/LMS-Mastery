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

        Schema::create('chat_logs', function (Blueprint $table) {
            $table->uuid('id')
                ->primary()
                ->default(DB::raw('gen_random_uuid()'));

            $table->text('student_id');
            $table->text('thread_id');
            $table->text('model_version')->nullable();
            $table->integer('token_count')->nullable();
            $table->double('latency_ms')->nullable();
            $table->integer('k_retrieval')->nullable();
            $table->boolean('whether_cited')->default(false);
            $table->text('cited_material_ids')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['student_id', 'thread_id']);
            $table->index('created_at');
        });

        DB::statement(
            "ALTER TABLE chat_logs
             ALTER COLUMN cited_material_ids
             TYPE TEXT[]
             USING CASE
                 WHEN cited_material_ids IS NULL OR cited_material_ids = ''
                 THEN NULL
                 ELSE string_to_array(cited_material_ids, ',')
             END"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_logs');
    }
};
