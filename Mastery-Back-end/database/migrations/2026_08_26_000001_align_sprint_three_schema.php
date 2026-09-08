<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('documents')) {
            Schema::create('documents', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->string('title');
                $table->text('file_path')->nullable();
                $table->text('file_hash')->nullable();
                $table->string('file_mime')->nullable();
                $table->date('release_date')->nullable();
                $table->integer('session_num')->nullable();
                $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('status')->default('draft');
                $table->timestamps();
            });
        } else {
            if (Schema::hasColumn('documents', 'group_id')) {
                Schema::table('documents', function (Blueprint $table) {
                    $table->dropColumn('group_id');
                });
            }
            if (Schema::hasColumn('documents', 'release_date')) {
                Schema::table('documents', function (Blueprint $table) {
                    $table->date('release_date')->nullable()->change();
                });
            }
            if (! Schema::hasColumn('documents', 'file_hash')) {
                Schema::table('documents', fn (Blueprint $table) => $table->text('file_hash')->nullable());
            }
            if (! Schema::hasColumn('documents', 'session_num')) {
                Schema::table('documents', fn (Blueprint $table) => $table->integer('session_num')->nullable());
            }
        }

        if (! Schema::hasTable('chat_logs')) {
            Schema::create('chat_logs', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->foreignUuid('student_id')->nullable()->constrained('students')->nullOnDelete();
                $table->string('model_version')->nullable();
                $table->unsignedInteger('token_count')->nullable();
                $table->double('latency_ms')->nullable();
                $table->text('prompt')->nullable();
                $table->text('response')->nullable();
                $table->timestamps();
            });
            $this->addTextArrayColumn('chat_logs', 'cited_material_ids');
        } else {
            if (Schema::hasColumn('chat_logs', 'model') && ! Schema::hasColumn('chat_logs', 'model_version')) {
                Schema::table('chat_logs', fn (Blueprint $table) => $table->renameColumn('model', 'model_version'));
            }
            if (Schema::hasColumn('chat_logs', 'token') && ! Schema::hasColumn('chat_logs', 'token_count')) {
                Schema::table('chat_logs', function (Blueprint $table) {
                    $table->dropColumn('token');
                    $table->unsignedInteger('token_count')->nullable();
                });
            }
            if (Schema::hasColumn('chat_logs', 'latency') && ! Schema::hasColumn('chat_logs', 'latency_ms')) {
                Schema::table('chat_logs', fn (Blueprint $table) => $table->renameColumn('latency', 'latency_ms'));
            }
            $this->addTextArrayColumn('chat_logs', 'cited_material_ids');
        }

        if (! Schema::hasTable('break_logs')) {
            Schema::create('break_logs', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->foreignUuid('student_id')->nullable()->constrained('students')->nullOnDelete();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('ended_at')->nullable();
                $table->text('context')->nullable();
                $table->unsignedInteger('duration_seconds')->nullable();
                $table->timestamps();
            });
        } elseif (Schema::hasColumn('break_logs', 'context')) {
            Schema::table('break_logs', fn (Blueprint $table) => $table->text('context')->nullable()->change());
        }

        if (Schema::hasTable('conversations') && ! Schema::hasTable('chat_messages')) {
            Schema::rename('conversations', 'chat_messages');
        }

        if (! Schema::hasTable('chat_messages')) {
            Schema::create('chat_messages', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->foreignUuid('student_id')->nullable()->constrained('students')->nullOnDelete();
                $table->text('group_id')->nullable();
                $table->string('role')->nullable();
                $table->text('content')->nullable();
                $table->timestamps();
            });
        } elseif (! Schema::hasColumn('chat_messages', 'group_id')) {
            Schema::table('chat_messages', fn (Blueprint $table) => $table->text('group_id')->nullable());
        }

        if (Schema::hasTable('sessions') && Schema::hasColumn('sessions', 'group_id')) {
            Schema::table('sessions', fn (Blueprint $table) => $table->dropColumn('group_id'));
        }

        if (Schema::hasTable('course_sessions') && Schema::hasColumn('course_sessions', 'group_id')) {
            Schema::table('course_sessions', fn (Blueprint $table) => $table->dropColumn('group_id'));
        }

        if (! Schema::hasTable('modules')) {
            Schema::create('modules', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->string('name');
                $table->string('code')->nullable();
                $table->text('description')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        } elseif (Schema::hasColumn('modules', 'group_id')) {
            Schema::table('modules', fn (Blueprint $table) => $table->dropColumn('group_id'));
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_messages');
        Schema::dropIfExists('break_logs');
        Schema::dropIfExists('chat_logs');
        Schema::dropIfExists('documents');
        Schema::dropIfExists('modules');
    }

    private function addTextArrayColumn(string $table, string $column): void
    {
        if (Schema::hasColumn($table, $column)) {
            return;
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE {$table} ADD COLUMN {$column} text[] NULL");

            return;
        }

        Schema::table($table, fn (Blueprint $blueprint) => $blueprint->json($column)->nullable());
    }
};
