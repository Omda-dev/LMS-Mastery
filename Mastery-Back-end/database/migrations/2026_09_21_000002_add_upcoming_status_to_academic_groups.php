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
                WHEN LOWER(status::text) IN ('end', 'completed', 'cancelled') THEN 'end'
                WHEN LOWER(status::text) IN ('upcoming', 'start', 'planned') THEN 'upcoming'
                ELSE 'active'
            END"),
        ]);

        try {
            DB::statement("ALTER TABLE groups ADD CONSTRAINT groups_status_check CHECK (status IN ('upcoming', 'active', 'end'))");
        } catch (\Throwable) {
        }

        try {
            DB::statement("ALTER TABLE groups ALTER COLUMN status SET DEFAULT 'upcoming'");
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
                WHEN LOWER(status::text) = 'end' THEN 'end'
                ELSE 'active'
            END"),
        ]);

        try {
            DB::statement('ALTER TABLE groups DROP CONSTRAINT IF EXISTS groups_status_check');
        } catch (\Throwable) {
        }

        try {
            DB::statement("ALTER TABLE groups ALTER COLUMN status SET DEFAULT 'active'");
        } catch (\Throwable) {
        }
    }
};
