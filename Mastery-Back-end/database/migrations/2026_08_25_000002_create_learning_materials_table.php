<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('learning_materials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('uploaded_by')->constrained('users')->cascadeOnDelete();
            $table->string('name');
            $table->string('original_name');
            $table->string('disk', 40)->default('local');
            $table->string('path');
            $table->string('mime_type')->nullable();
            $table->unsignedBigInteger('size_bytes');
            $table->string('diploma')->nullable();
            $table->string('session')->nullable();
            $table->string('status', 30)->default('processing');
            $table->timestamp('deletion_requested_at')->nullable();
            $table->foreignId('deletion_requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'deletion_requested_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('learning_materials');
    }
};
