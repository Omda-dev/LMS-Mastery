<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('topics', function (Blueprint $table) {
            if (! Schema::hasColumn('topics', 'diploma_node_id')) {
                $table->foreignUuid('diploma_node_id')
                    ->nullable()
                    ->constrained('academic_nodes')
                    ->nullOnDelete();
            }
            if (! Schema::hasColumn('topics', 'kind')) {
                $table->string('kind', 16)->default('topic');
            }
            if (! Schema::hasColumn('topics', 'status')) {
                $table->string('status', 16)->default('active');
            }
            if (! Schema::hasColumn('topics', 'display_order')) {
                $table->unsignedInteger('display_order')->default(0);
            }
            if (! Schema::hasColumn('topics', 'retired_at')) {
                $table->timestamp('retired_at')->nullable();
            }
            if (! Schema::hasColumn('topics', 'retired_by')) {
                $table->foreignId('retired_by')
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();
            }
        });

        $this->ensureIndex('topics', 'topics_diploma_kind_status_index', ['diploma_node_id', 'kind', 'status']);
        $this->ensureIndex('topics', 'topics_parent_order_index', ['parent_topic_id', 'display_order']);

        if (! Schema::hasTable('session_topic')) {
            Schema::create('session_topic', function (Blueprint $table) {
                $table->foreignUuid('session_id')
                    ->constrained('academic_nodes')
                    ->cascadeOnDelete();
                $table->foreignUuid('topic_id')
                    ->constrained('topics')
                    ->cascadeOnDelete();
                $table->decimal('weight_percentage', 5, 2)->nullable();
                $table->unsignedInteger('display_order')->default(0);
                $table->timestamps();

                $table->primary(['session_id', 'topic_id']);
                $table->index(['session_id', 'display_order']);
            });
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE topics DROP CONSTRAINT IF EXISTS topics_kind_check');
            DB::statement('ALTER TABLE topics DROP CONSTRAINT IF EXISTS topics_status_check');
            DB::statement('ALTER TABLE session_topic DROP CONSTRAINT IF EXISTS session_topic_weight_check');
            DB::statement("ALTER TABLE topics ADD CONSTRAINT topics_kind_check CHECK (kind IN ('group', 'topic'))");
            DB::statement("ALTER TABLE topics ADD CONSTRAINT topics_status_check CHECK (status IN ('active', 'retired'))");
            DB::statement('ALTER TABLE session_topic ADD CONSTRAINT session_topic_weight_check CHECK (weight_percentage IS NULL OR (weight_percentage >= 0 AND weight_percentage <= 100))');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('session_topic');

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE topics DROP CONSTRAINT IF EXISTS topics_kind_check');
            DB::statement('ALTER TABLE topics DROP CONSTRAINT IF EXISTS topics_status_check');
        }

        Schema::table('topics', function (Blueprint $table) {
            if (Schema::hasColumn('topics', 'diploma_node_id')) {
                $table->dropForeign(['diploma_node_id']);
            }
            if (Schema::hasColumn('topics', 'retired_by')) {
                $table->dropForeign(['retired_by']);
            }
            $table->dropColumn(array_values(array_filter([
                Schema::hasColumn('topics', 'diploma_node_id') ? 'diploma_node_id' : null,
                Schema::hasColumn('topics', 'kind') ? 'kind' : null,
                Schema::hasColumn('topics', 'status') ? 'status' : null,
                Schema::hasColumn('topics', 'display_order') ? 'display_order' : null,
                Schema::hasColumn('topics', 'retired_at') ? 'retired_at' : null,
                Schema::hasColumn('topics', 'retired_by') ? 'retired_by' : null,
            ])));
        });
    }

    private function ensureIndex(string $table, string $index, array $columns): void
    {
        $indexes = collect(Schema::getConnection()->getSchemaBuilder()->getIndexes($table) ?? [])
            ->pluck('name');

        if ($indexes->contains($index)) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($columns, $index) {
            $blueprint->index($columns, $index);
        });
    }
};
