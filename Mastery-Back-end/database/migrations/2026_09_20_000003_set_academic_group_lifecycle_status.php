<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('groups') || ! Schema::hasColumn('groups', 'status')) {
            return;
        }

        try {
            DB::statement('ALTER TABLE groups ALTER COLUMN status DROP DEFAULT');
        } catch (\Throwable) {
        }

        try {
            DB::statement('ALTER TABLE groups ALTER COLUMN status TYPE varchar(32) USING status::text');
        } catch (\Throwable) {
        }

        try {
            DB::statement('ALTER TABLE groups DROP CONSTRAINT IF EXISTS groups_status_check');
        } catch (\Throwable) {
        }

        DB::table('groups')->update([
            'status' => DB::raw("CASE
                WHEN LOWER(status::text) IN ('active', 'in_progress') THEN 'in_progress'
                WHEN LOWER(status::text) IN ('completed', 'cancelled', 'end') THEN 'end'
                ELSE 'start'
            END"),
        ]);

        try {
            DB::statement("ALTER TABLE groups ALTER COLUMN status SET DEFAULT 'start'");
        } catch (\Throwable) {
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('groups') || ! Schema::hasColumn('groups', 'status')) {
            return;
        }

        DB::table('groups')->update([
            'status' => DB::raw("CASE
                WHEN LOWER(status::text) = 'in_progress' THEN 'active'
                WHEN LOWER(status::text) = 'end' THEN 'completed'
                ELSE 'planned'
            END"),
        ]);
    }
};
