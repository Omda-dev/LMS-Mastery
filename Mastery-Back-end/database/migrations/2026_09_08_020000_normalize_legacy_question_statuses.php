<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('questions')) {
            // Normalize any legacy 'practice' status to 'approved'
            DB::table('questions')
                ->where('status', 'practice')
                ->update(['status' => 'approved']);

            // If PostgreSQL is used, update check constraint to safely allow 'practice'
            if (DB::getDriverName() === 'pgsql') {
                DB::statement('ALTER TABLE questions DROP CONSTRAINT IF EXISTS questions_status_check');
                DB::statement("ALTER TABLE questions ADD CONSTRAINT questions_status_check CHECK (status IN ('draft', 'review', 'in_review', 'approved', 'rejected', 'archived', 'retired', 'practice'))");
            }
        }
    }

    public function down(): void
    {
        // No-op
    }
};
