<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'status')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('status', 20)->default('active')->after('password');
                $table->index('status');
            });
        }

        if (! Schema::hasColumn('groups', 'academic_node_id')) {
            Schema::table('groups', function (Blueprint $table) {
                $table->foreignUuid('academic_node_id')
                    ->nullable()
                    ->after('external_id')
                    ->constrained('academic_nodes')
                    ->nullOnDelete();
            });
        }

        if (! Schema::hasColumn('courses', 'academic_node_id')) {
            Schema::table('courses', function (Blueprint $table) {
                $table->foreignUuid('academic_node_id')
                    ->nullable()
                    ->after('diploma_id')
                    ->constrained('academic_nodes')
                    ->nullOnDelete();
            });
        }

        if (! Schema::hasColumn('submissions', 'attachment_url')) {
            Schema::table('submissions', function (Blueprint $table) {
                $table->string('attachment_url')->nullable()->after('content');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('submissions', 'attachment_url')) {
            Schema::table('submissions', fn (Blueprint $table) => $table->dropColumn('attachment_url'));
        }

        if (Schema::hasColumn('courses', 'academic_node_id')) {
            Schema::table('courses', function (Blueprint $table) {
                $table->dropConstrainedForeignId('academic_node_id');
            });
        }

        if (Schema::hasColumn('groups', 'academic_node_id')) {
            Schema::table('groups', function (Blueprint $table) {
                $table->dropConstrainedForeignId('academic_node_id');
            });
        }

        if (Schema::hasColumn('users', 'status')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropIndex(['status']);
                $table->dropColumn('status');
            });
        }
    }
};
