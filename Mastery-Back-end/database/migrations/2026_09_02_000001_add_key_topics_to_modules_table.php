<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE modules ADD COLUMN key_topics TEXT[] NOT NULL DEFAULT '{}'");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE modules DROP COLUMN key_topics');
    }
};