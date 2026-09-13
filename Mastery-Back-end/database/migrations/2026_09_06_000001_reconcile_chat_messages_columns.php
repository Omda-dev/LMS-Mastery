<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reconciles two different shapes of the chat_messages table:
 *
 *  - The AI service (sql/schema.sql) reads and writes a `messages` column (jsonb).
 *  - ChatController writes one row per message, with `role` and `content`.
 *
 * This makes the two newer columns optional and gives `messages` a default, so
 * a write from either side cannot break a NOT NULL constraint.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('chat_messages')) {
            return;
        }

        Schema::table('chat_messages', function (Blueprint $table) {
            if (! Schema::hasColumn('chat_messages', 'role')) {
                $table->string('role')->nullable();
            }
            if (! Schema::hasColumn('chat_messages', 'content')) {
                $table->text('content')->nullable();
            }
        });

        if (Schema::hasColumn('chat_messages', 'messages')) {
            DB::statement("ALTER TABLE chat_messages ALTER COLUMN messages SET DEFAULT '[]'::jsonb");
            DB::statement('ALTER TABLE chat_messages ALTER COLUMN messages DROP NOT NULL');
        }

        // The AI service declares thread_id NOT NULL; Laravel sometimes leaves it empty.
        if (Schema::hasColumn('chat_messages', 'thread_id')) {
            DB::statement('ALTER TABLE chat_messages ALTER COLUMN thread_id DROP NOT NULL');
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('chat_messages')) {
            return;
        }

        Schema::table('chat_messages', function (Blueprint $table) {
            foreach (['role', 'content'] as $column) {
                if (Schema::hasColumn('chat_messages', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        if (Schema::hasColumn('chat_messages', 'messages')) {
            DB::statement("UPDATE chat_messages SET messages = '[]'::jsonb WHERE messages IS NULL");
            DB::statement('ALTER TABLE chat_messages ALTER COLUMN messages SET NOT NULL');
            DB::statement('ALTER TABLE chat_messages ALTER COLUMN messages DROP DEFAULT');
        }
    }
};
