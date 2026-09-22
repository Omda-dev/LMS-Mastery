<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('topics')) {
            return;
        }

        Schema::table('topics', function (Blueprint $table) {
            if (! Schema::hasColumn('topics', 'course_node_id')) {
                $table->foreignUuid('course_node_id')
                    ->nullable()
                    ->after('academic_group_id')
                    ->constrained('academic_nodes')
                    ->nullOnDelete();
            }
            if (! Schema::hasColumn('topics', 'session_node_id')) {
                $table->foreignUuid('session_node_id')
                    ->nullable()
                    ->after('course_node_id')
                    ->constrained('academic_nodes')
                    ->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('topics')) {
            return;
        }

        Schema::table('topics', function (Blueprint $table) {
            if (Schema::hasColumn('topics', 'session_node_id')) {
                $table->dropConstrainedForeignId('session_node_id');
            }
            if (Schema::hasColumn('topics', 'course_node_id')) {
                $table->dropConstrainedForeignId('course_node_id');
            }
        });
    }
};
