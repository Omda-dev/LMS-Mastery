<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'notification_preferences')) {
            Schema::table('users', function (Blueprint $table) {
                $table->json('notification_preferences')->nullable();
            });
        }

        if (! Schema::hasTable('user_notifications')) {
            Schema::create('user_notifications', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->string('type', 40)->default('general');
                $table->string('title', 160);
                $table->text('message');
                $table->json('data')->nullable();
                $table->timestamp('read_at')->nullable();
                $table->timestamps();
                $table->index(['user_id', 'read_at']);
            });
        }

        if (! Schema::hasTable('platform_settings')) {
            Schema::create('platform_settings', function (Blueprint $table) {
                $table->string('key')->primary();
                $table->json('value');
                $table->string('label');
                $table->text('description')->nullable();
                $table->timestamps();
            });

            $now = now();
            DB::table('platform_settings')->insert([
                ['key' => 'self_registration', 'value' => json_encode(true), 'label' => 'Student self-registration', 'description' => 'Allow new students to create an account.', 'created_at' => $now, 'updated_at' => $now],
                ['key' => 'login_lock_minutes', 'value' => json_encode(5), 'label' => 'Login lock duration', 'description' => 'Minutes an email stays locked after five failed attempts.', 'created_at' => $now, 'updated_at' => $now],
                ['key' => 'notifications_enabled', 'value' => json_encode(true), 'label' => 'Notifications', 'description' => 'Enable in-app notifications.', 'created_at' => $now, 'updated_at' => $now],
                ['key' => 'crm_connected', 'value' => json_encode(false), 'label' => 'CRM connection', 'description' => 'Production CRM integration status.', 'created_at' => $now, 'updated_at' => $now],
                ['key' => 'ai_enabled', 'value' => json_encode(true), 'label' => 'AI assistant', 'description' => 'Allow the portal to call the configured AI provider.', 'created_at' => $now, 'updated_at' => $now],
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_settings');
        Schema::dropIfExists('user_notifications');
        if (Schema::hasColumn('users', 'notification_preferences')) {
            Schema::table('users', fn (Blueprint $table) => $table->dropColumn('notification_preferences'));
        }
    }
};

