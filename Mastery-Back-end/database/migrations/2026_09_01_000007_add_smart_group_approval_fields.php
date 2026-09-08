<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mastery_groups', function (Blueprint $table) {
            $table->string('source')->default('instructor')->after('purpose');
            $table->foreignUuid('focus_topic_id')->nullable()->after('source')->constrained('topics')->nullOnDelete();
            $table->text('approval_note')->nullable()->after('status');
            $table->foreignId('reviewed_by')->nullable()->after('approval_note')->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable()->after('reviewed_by');
        });
    }

    public function down(): void
    {
        Schema::table('mastery_groups', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reviewed_by');
            $table->dropConstrainedForeignId('focus_topic_id');
            $table->dropColumn(['source', 'approval_note', 'reviewed_at']);
        });
    }
};
