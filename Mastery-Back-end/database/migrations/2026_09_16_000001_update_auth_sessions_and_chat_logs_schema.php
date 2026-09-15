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
        if (Schema::hasTable('auth_sessions')) {
            Schema::table('auth_sessions', function (Blueprint $table) {
                if (! Schema::hasColumn('auth_sessions', 'user_id')) {
                    $table->foreignId('user_id')->nullable()->after('id')->constrained('users')->cascadeOnDelete();
                }
                if (! Schema::hasColumn('auth_sessions', 'token_hash')) {
                    $table->string('token_hash', 64)->nullable()->after('user_id')->unique();
                }
                if (! Schema::hasColumn('auth_sessions', 'family_id')) {
                    $table->string('family_id', 64)->nullable()->after('token_hash')->index();
                }
                if (! Schema::hasColumn('auth_sessions', 'expires_at')) {
                    $table->timestampTz('expires_at')->nullable()->after('family_id')->index();
                }
                if (! Schema::hasColumn('auth_sessions', 'revoked_at')) {
                    $table->timestampTz('revoked_at')->nullable()->after('expires_at')->index();
                }
                if (! Schema::hasColumn('auth_sessions', 'last_used_at')) {
                    $table->timestampTz('last_used_at')->nullable()->after('revoked_at');
                }
                if (! Schema::hasColumn('auth_sessions', 'ip_address')) {
                    $table->string('ip_address', 45)->nullable()->after('last_used_at');
                }
                if (! Schema::hasColumn('auth_sessions', 'user_agent')) {
                    $table->text('user_agent')->nullable()->after('ip_address');
                }
            });
        }

        if (Schema::hasTable('chat_logs')) {
            Schema::table('chat_logs', function (Blueprint $table) {
                if (! Schema::hasColumn('chat_logs', 'request_id')) {
                    $table->string('request_id', 64)->nullable()->after('id')->index();
                }
                if (! Schema::hasColumn('chat_logs', 'outcome')) {
                    $table->string('outcome', 32)->default('success')->after('cited_material_ids')->index();
                }
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('chat_logs')) {
            Schema::table('chat_logs', function (Blueprint $table) {
                if (Schema::hasColumn('chat_logs', 'outcome')) {
                    $table->dropColumn('outcome');
                }
                if (Schema::hasColumn('chat_logs', 'request_id')) {
                    $table->dropColumn('request_id');
                }
            });
        }

        if (Schema::hasTable('auth_sessions')) {
            Schema::table('auth_sessions', function (Blueprint $table) {
                if (Schema::hasColumn('auth_sessions', 'user_agent')) {
                    $table->dropColumn('user_agent');
                }
                if (Schema::hasColumn('auth_sessions', 'ip_address')) {
                    $table->dropColumn('ip_address');
                }
                if (Schema::hasColumn('auth_sessions', 'last_used_at')) {
                    $table->dropColumn('last_used_at');
                }
                if (Schema::hasColumn('auth_sessions', 'revoked_at')) {
                    $table->dropColumn('revoked_at');
                }
                if (Schema::hasColumn('auth_sessions', 'expires_at')) {
                    $table->dropColumn('expires_at');
                }
                if (Schema::hasColumn('auth_sessions', 'family_id')) {
                    $table->dropColumn('family_id');
                }
                if (Schema::hasColumn('auth_sessions', 'token_hash')) {
                    $table->dropColumn('token_hash');
                }
                if (Schema::hasColumn('auth_sessions', 'user_id')) {
                    $table->dropForeign(['user_id']);
                    $table->dropColumn('user_id');
                }
            });
        }
    }
};
