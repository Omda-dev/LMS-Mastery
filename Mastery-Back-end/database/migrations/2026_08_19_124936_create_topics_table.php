<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('topics', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->string('crm_external_id')->nullable()->unique();

            $table->uuid('parent_topic_id')->nullable();

            $table->string('name');
            $table->string('code')->nullable();
            $table->text('description')->nullable();

            $table->boolean('is_active')->default(true);

            $table->timestamp('last_synced_at')->nullable();

            $table->timestamps();

            $table->index([
                'parent_topic_id',
                'is_active',
            ]);
        });

        Schema::table('topics', function (Blueprint $table) {
            $table->foreign('parent_topic_id')
                ->references('id')
                ->on('topics')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('topics');
    }
};