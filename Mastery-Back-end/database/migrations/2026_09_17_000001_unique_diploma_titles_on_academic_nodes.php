<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('academic_nodes')) {
            return;
        }

        $driver = Schema::getConnection()->getDriverName();

        if ($driver === 'pgsql') {
            DB::statement("
                CREATE UNIQUE INDEX IF NOT EXISTS academic_nodes_unique_diploma_title
                ON academic_nodes (LOWER(TRIM(title)))
                WHERE level = 'diploma'
            ");

            return;
        }

        if ($driver === 'sqlite') {
            DB::statement("
                CREATE UNIQUE INDEX IF NOT EXISTS academic_nodes_unique_diploma_title
                ON academic_nodes (title COLLATE NOCASE)
                WHERE level = 'diploma'
            ");
        }
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS academic_nodes_unique_diploma_title');
    }
};
