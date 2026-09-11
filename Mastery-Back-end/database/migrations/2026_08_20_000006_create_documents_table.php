<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('CREATE EXTENSION IF NOT EXISTS pgcrypto');
        }

        Schema::create('documents', function (Blueprint $table) {
            $table->uuid('id')
                ->primary()
                ->default(DB::raw('gen_random_uuid()'));

            $table->text('diploma_id')->nullable();
            $table->integer('module_id')->nullable();
            $table->text('session_id')->nullable();
            $table->text('source_file');
            $table->text('file_type')->nullable();
            $table->text('content_type')->nullable();
            $table->text('status')->default('pending');
            $table->date('release_date')->nullable();
            $table->text('content')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->text('file_hash')->nullable()->index();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->integer('session_num')->nullable();
        });

        if ($this->vectorExtensionIsAvailable()) {
            DB::statement('CREATE EXTENSION IF NOT EXISTS vector');

            if (! Schema::hasColumn('documents', 'embedding')) {
                DB::statement(
                    'ALTER TABLE documents ADD COLUMN embedding vector(1024)'
                );
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('documents');
    }

    private function vectorExtensionIsAvailable(): bool
    {
        if (DB::getDriverName() !== 'pgsql') {
            return false;
        }

        $extension = DB::selectOne(
            "SELECT EXISTS (SELECT 1 FROM pg_available_extensions WHERE name = 'vector') AS available"
        );

        return (bool) ($extension->available ?? false);
    }
};
