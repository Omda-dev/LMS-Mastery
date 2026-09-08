<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('academic_scope_assignments', function (Blueprint $table) {
            $table->dropUnique('academic_scope_assignments_user_id_unique');
            $table->unique(
                ['user_id', 'diploma_node_id', 'group_id'],
                'academic_scope_assignments_user_diploma_group_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::table('academic_scope_assignments', function (Blueprint $table) {
            $table->dropUnique('academic_scope_assignments_user_diploma_group_unique');
            $table->unique('user_id', 'academic_scope_assignments_user_id_unique');
        });
    }
};
