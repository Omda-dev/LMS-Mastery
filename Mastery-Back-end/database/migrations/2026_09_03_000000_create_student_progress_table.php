<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('student_progress', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->text('student_id')->index();
            $table->text('diploma_id');
            $table->text('group_id');
            $table->integer('current_module')->default(0);
            $table->integer('current_session')->default(1);
            $table->string('status')->default('enrolled');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['student_id', 'group_id']);
            $table->index(['diploma_id', 'group_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_progress');
    }
};
