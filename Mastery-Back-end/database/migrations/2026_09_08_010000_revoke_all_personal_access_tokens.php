<?php

use Illuminate\Database\Migrations\Migration;
use Laravel\Sanctum\PersonalAccessToken;

return new class extends Migration
{
    /**
     * Run the migrations.
     * Revoke all legacy personal access tokens system-wide.
     */
    public function up(): void
    {
        PersonalAccessToken::query()->delete();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Tokens cannot be restored once deleted.
    }
};
