<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('students')) {
            return;
        }

        Schema::table('students', function (Blueprint $table): void {
            if (! Schema::hasColumn('students', 'available_study_days')) {
                $table->json('available_study_days')->nullable();
            }

            if (! Schema::hasColumn('students', 'available_minutes_per_day')) {
                $table->unsignedInteger('available_minutes_per_day')->default(120);
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('students')) {
            return;
        }

        Schema::table('students', function (Blueprint $table): void {
            if (Schema::hasColumn('students', 'available_minutes_per_day')) {
                $table->dropColumn('available_minutes_per_day');
            }

            if (Schema::hasColumn('students', 'available_study_days')) {
                $table->dropColumn('available_study_days');
            }
        });
    }
};
