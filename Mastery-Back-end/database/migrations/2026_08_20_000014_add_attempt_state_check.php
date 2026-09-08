<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE attempts DROP CONSTRAINT IF EXISTS attempts_status_check');
        DB::statement("ALTER TABLE attempts ADD CONSTRAINT attempts_state_check CHECK (state IN ('in_progress', 'submitted', 'auto_submitted', 'graded', 'expired', 'abandoned', 'cancelled'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE attempts DROP CONSTRAINT IF EXISTS attempts_state_check');
    }
};
