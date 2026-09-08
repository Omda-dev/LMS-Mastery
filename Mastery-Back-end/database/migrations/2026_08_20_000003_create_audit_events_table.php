<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('audit_events')) {
            return;
        }

        Schema::create('audit_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event_type', 40);
            $table->string('action', 80);
            $table->string('source_ip', 64)->nullable();
            $table->string('outcome', 24);
            $table->json('metadata')->nullable();
            $table->timestamp('occurred_at');
            $table->timestamps();
            $table->index(['event_type', 'outcome', 'occurred_at']);
        });
    }

    public function down(): void
    {
        // The table may predate this reconstructed migration; never remove it implicitly.
    }
};
