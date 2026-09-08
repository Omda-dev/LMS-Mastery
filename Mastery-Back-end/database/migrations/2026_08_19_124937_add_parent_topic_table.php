<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('topics', 'parent_topic_id')) {
            return;
        }

        Schema::table('topics', function (Blueprint $table) {
            $table->foreignUuid('parent_topic_id')
                ->nullable()
                ->constrained('topics')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('topics', 'parent_topic_id')) {
            return;
        }

        Schema::table('topics', function (Blueprint $table) {
            $table->dropForeign(['parent_topic_id']);
            $table->dropColumn('parent_topic_id');
        });
    }
};
