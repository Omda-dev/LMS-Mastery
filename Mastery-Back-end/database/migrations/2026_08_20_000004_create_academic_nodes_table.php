<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('academic_nodes')) {
            return;
        }

        Schema::create('academic_nodes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('parent_id')->nullable();
            $table->string('level', 16);
            $table->string('title');
            $table->string('status', 16)->default('active');
            $table->timestamps();
            $table->index(['level', 'status']);
            $table->index('parent_id');
        });

        Schema::table('academic_nodes', function (Blueprint $table): void {
            $table->foreign('parent_id')->references('id')->on('academic_nodes')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        // The table may predate this reconstructed migration; never remove it implicitly.
    }
};
