<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('playlists', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('external_id')->nullable()->index();
            $table->string('provider')->default('youtube');
            $table->text('url')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('playlist_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('playlist_id');
            $table->uuid('course_session_id')->nullable();
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('video_id');
            $table->string('provider')->default('youtube');
            $table->text('url');
            $table->integer('duration_seconds')->default(0);
            $table->integer('sequence')->default(1);
            $table->timestamps();

            $table->foreign('playlist_id')
                ->references('id')
                ->on('playlists')
                ->onDelete('cascade');

            $table->foreign('course_session_id')
                ->references('id')
                ->on('course_sessions')
                ->onDelete('set null');

            $table->index(['playlist_id', 'sequence']);
            $table->index('course_session_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('playlist_items');
        Schema::dropIfExists('playlists');
    }
};
