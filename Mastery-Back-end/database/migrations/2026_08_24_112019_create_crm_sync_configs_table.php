<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('crm_sync_configs', function (Blueprint $table) {
            $table->id();
            $table->string('entity_type');
            $table->string('schedule')->nullable();
            $table->boolean('is_enabled')->default(true);
            $table->jsonb('configuration')->nullable();
            $table->timestamp('last_run_at')->nullable();
            $table->timestamps();
            $table->unique('entity_type');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('crm_sync_configs');
    }
};
