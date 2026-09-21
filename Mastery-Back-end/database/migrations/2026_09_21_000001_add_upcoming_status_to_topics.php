<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('topics') || ! Schema::hasColumn('topics', 'status')) {
            return;
        }

        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('ALTER TABLE topics DROP CONSTRAINT IF EXISTS topics_status_check');
        DB::statement("ALTER TABLE topics ADD CONSTRAINT topics_status_check CHECK (status IN ('upcoming', 'active', 'retired'))");
    }

    public function down(): void
    {
        if (! Schema::hasTable('topics') || ! Schema::hasColumn('topics', 'status')) {
            return;
        }

        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('ALTER TABLE topics DROP CONSTRAINT IF EXISTS topics_status_check');
        DB::statement("ALTER TABLE topics ADD CONSTRAINT topics_status_check CHECK (status IN ('active', 'retired'))");
    }
};
