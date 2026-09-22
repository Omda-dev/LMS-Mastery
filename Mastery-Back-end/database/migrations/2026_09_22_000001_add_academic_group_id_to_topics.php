<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('topics') || Schema::hasColumn('topics', 'academic_group_id')) {
            return;
        }

        Schema::table('topics', function (Blueprint $table) {
            $table->foreignUuid('academic_group_id')
                ->nullable()
                ->constrained('groups')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('topics') || ! Schema::hasColumn('topics', 'academic_group_id')) {
            return;
        }

        Schema::table('topics', function (Blueprint $table) {
            $table->dropConstrainedForeignId('academic_group_id');
        });
    }
};
