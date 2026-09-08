<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sessions_chatbot', function (Blueprint $table) {
            $table->text('diploma_id');
            $table->integer('module_id');
            $table->text('session_id');
            $table->text('session_name')->nullable();
            $table->timestampTz('updated_at')->useCurrent();

            $table->primary([
                'diploma_id',
                'module_id',
                'session_id'
            ]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sessions');
    }
};