<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('learning_materials', function (Blueprint $table) {
            if (! Schema::hasColumn('learning_materials', 'diploma_node_id')) {
                $table->foreignUuid('diploma_node_id')->nullable()->after('size_bytes')
                    ->constrained('academic_nodes')->nullOnDelete();
            }
            if (! Schema::hasColumn('learning_materials', 'session_node_id')) {
                $table->foreignUuid('session_node_id')->nullable()->after('diploma_node_id')
                    ->constrained('academic_nodes')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('learning_materials', function (Blueprint $table) {
            if (Schema::hasColumn('learning_materials', 'session_node_id')) {
                $table->dropConstrainedForeignId('session_node_id');
            }
            if (Schema::hasColumn('learning_materials', 'diploma_node_id')) {
                $table->dropConstrainedForeignId('diploma_node_id');
            }
        });
    }
};
