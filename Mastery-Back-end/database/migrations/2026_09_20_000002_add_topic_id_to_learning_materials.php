<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('learning_materials', function (Blueprint $table) {
            if (! Schema::hasColumn('learning_materials', 'topic_id')) {
                $table->foreignUuid('topic_id')
                    ->nullable()
                    ->after('session_node_id')
                    ->constrained('topics')
                    ->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('learning_materials', function (Blueprint $table) {
            if (Schema::hasColumn('learning_materials', 'topic_id')) {
                $table->dropConstrainedForeignId('topic_id');
            }
        });
    }
};
