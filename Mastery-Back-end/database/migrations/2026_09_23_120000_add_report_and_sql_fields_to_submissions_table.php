<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('submissions', function (Blueprint $table) {
            $table->string('report_original_name')->nullable()->after('attachment_url');
            $table->string('report_disk', 40)->nullable()->after('report_original_name');
            $table->string('report_path')->nullable()->after('report_disk');
            $table->string('report_mime_type')->nullable()->after('report_path');
            $table->unsignedBigInteger('report_size_bytes')->nullable()->after('report_mime_type');
            $table->text('sql_content')->nullable()->after('report_size_bytes');
        });
    }

    public function down(): void
    {
        Schema::table('submissions', function (Blueprint $table) {
            $table->dropColumn([
                'report_original_name',
                'report_disk',
                'report_path',
                'report_mime_type',
                'report_size_bytes',
                'sql_content',
            ]);
        });
    }
};
