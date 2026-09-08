<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('academic_nodes', function (Blueprint $table) {
            if (! Schema::hasColumn('academic_nodes', 'deletion_requested_at')) {
                $table->timestamp('deletion_requested_at')->nullable();
            }
            if (! Schema::hasColumn('academic_nodes', 'deletion_requested_by')) {
                $table->foreignId('deletion_requested_by')->nullable()->constrained('users')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('academic_nodes', function (Blueprint $table) {
            if (Schema::hasColumn('academic_nodes', 'deletion_requested_by')) {
                $table->dropConstrainedForeignId('deletion_requested_by');
            }
            if (Schema::hasColumn('academic_nodes', 'deletion_requested_at')) {
                $table->dropColumn('deletion_requested_at');
            }
        });
    }
};
