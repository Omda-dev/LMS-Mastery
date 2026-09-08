<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * التوفيق بين شكلين مختلفين لجدول chat_messages:
 *
 *  - خدمة الـ AI (sql/schema.sql) بتكتب وتقرا عمود `messages` (jsonb).
 *  - ChatController بيكتب صف لكل رسالة بأعمدة `role` و `content`.
 *
 * الميجريشن بتخلي العمودين الجديدين اختياريين وبتدي `messages` قيمة افتراضية
 * عشان الكتابة من أي ناحية ما تكسرش قيد NOT NULL.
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

        // خدمة الـ AI بتعمل thread_id NOT NULL، وLaravel بيسيبه فاضي أحياناً.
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
