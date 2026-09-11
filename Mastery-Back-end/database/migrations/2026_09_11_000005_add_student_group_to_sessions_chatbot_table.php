<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sessions_chatbot')) {
            return;
        }

        if (! Schema::hasColumn('sessions_chatbot', 'student_id')) {
            Schema::table('sessions_chatbot', function (Blueprint $table) {
                $table->text('student_id')->nullable();
            });
        }

        if (! Schema::hasColumn('sessions_chatbot', 'group_id')) {
            Schema::table('sessions_chatbot', function (Blueprint $table) {
                $table->text('group_id')->nullable();
            });
        }

        if (! Schema::hasColumn('sessions_chatbot', 'metadata')) {
            Schema::table('sessions_chatbot', function (Blueprint $table) {
                $table->jsonb('metadata')->nullable();
            });
        }

        if (! Schema::hasColumn('sessions_chatbot', 'created_at')) {
            Schema::table('sessions_chatbot', function (Blueprint $table) {
                $table->timestampTz('created_at')->useCurrent();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('sessions_chatbot')) {
            Schema::table('sessions_chatbot', function (Blueprint $table) {
                $columns = array_filter(['student_id', 'group_id', 'created_at'], fn ($c) => Schema::hasColumn('sessions_chatbot', $c));
                if ($columns !== []) {
                    $table->dropColumn($columns);
                }
            });
        }
    }
};
