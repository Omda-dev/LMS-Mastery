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
        Schema::create('assessment_embeddings', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(\Illuminate\Support\Facades\DB::raw('gen_random_uuid()'));
            $table->text('assessment_id');
            $table->string('assessment_type', 50);
            $table->text('diploma_id')->nullable();
            $table->text('module_id')->nullable();
            $table->text('session_id')->nullable();
            $table->text('content_chunk');
            $table->jsonb('metadata')->default('{}');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index(['assessment_id', 'assessment_type']);
        });

        if (\Illuminate\Support\Facades\DB::getDriverName() === 'pgsql') {
            $hasVector = (bool) (\Illuminate\Support\Facades\DB::selectOne(
                "SELECT EXISTS (SELECT 1 FROM pg_available_extensions WHERE name = 'vector') AS available"
            )->available ?? false);

            if ($hasVector) {
                \Illuminate\Support\Facades\DB::statement('CREATE EXTENSION IF NOT EXISTS vector');
                \Illuminate\Support\Facades\DB::statement('ALTER TABLE assessment_embeddings ADD COLUMN embedding vector(1024) NOT NULL');
                \Illuminate\Support\Facades\DB::statement(
                    'CREATE INDEX IF NOT EXISTS idx_assessment_embeddings_hnsw ON assessment_embeddings USING hnsw (embedding vector_cosine_ops)'
                );
            } else {
                \Illuminate\Support\Facades\DB::statement('ALTER TABLE assessment_embeddings ADD COLUMN embedding JSONB NOT NULL');
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('assessment_embeddings');
    }
};
