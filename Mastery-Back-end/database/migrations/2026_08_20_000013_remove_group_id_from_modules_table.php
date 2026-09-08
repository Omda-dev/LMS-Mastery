<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('modules', 'group_id')) {
            return;
        }

        Schema::table('modules', function (Blueprint $table): void {
            $table->dropColumn('group_id');
        });
    }

    public function down(): void
    {
    }
};
