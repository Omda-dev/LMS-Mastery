<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('smart_group_memberships', function (Blueprint $table) {
            $table->string('source')->default('ai')->after('student_id');
            $table->foreignId('added_by')->nullable()->after('source')->constrained('users')->nullOnDelete();

            $table->dropForeign(['evaluation_id']);
            $table->dropUnique(['group_id', 'student_id', 'evaluation_id']);
        });

        Schema::table('smart_group_memberships', function (Blueprint $table) {
            $table->uuid('evaluation_id')->nullable()->change();

            $table->foreign('evaluation_id')
                ->references('id')
                ->on('smart_group_evaluations')
                ->cascadeOnDelete();

            $table->unique(['group_id', 'student_id']);
        });
    }

    public function down(): void
    {
        Schema::table('smart_group_memberships', function (Blueprint $table) {
            $table->dropUnique(['group_id', 'student_id']);
            $table->dropForeign(['evaluation_id']);
            $table->dropConstrainedForeignId('added_by');
            $table->dropColumn('source');
        });

        Schema::table('smart_group_memberships', function (Blueprint $table) {
            $table->uuid('evaluation_id')->nullable(false)->change();

            $table->foreign('evaluation_id')
                ->references('id')
                ->on('smart_group_evaluations')
                ->cascadeOnDelete();

            $table->unique(['group_id', 'student_id', 'evaluation_id']);
        });
    }
};
