<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * MST-US-011: referenced Topics must remain historically stable.
     * Restrict deletes at the database layer so a bypass of the API cannot
     * null Question topic_ids or cascade-delete Plan Items / session links.
     */
    public function up(): void
    {
        $this->restrictTopicForeign('questions', 'topic_id');
        $this->restrictTopicForeign('plan_items', 'topic_id');
        $this->restrictTopicForeign('session_topic', 'topic_id');
        $this->restrictTopicForeign('mastery_groups', 'focus_topic_id');
        $this->restrictTopicForeign('topics', 'parent_topic_id');
    }

    public function down(): void
    {
        $this->restoreTopicForeign('questions', 'topic_id', 'set null');
        $this->restoreTopicForeign('plan_items', 'topic_id', 'cascade');
        $this->restoreTopicForeign('session_topic', 'topic_id', 'cascade');
        $this->restoreTopicForeign('mastery_groups', 'focus_topic_id', 'set null');
        $this->restoreTopicForeign('topics', 'parent_topic_id', 'set null');
    }

    private function restrictTopicForeign(string $table, string $column): void
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($column) {
            $blueprint->dropForeign([$column]);
        });

        Schema::table($table, function (Blueprint $blueprint) use ($column) {
            $blueprint->foreign($column)
                ->references('id')
                ->on('topics')
                ->restrictOnDelete();
        });
    }

    private function restoreTopicForeign(string $table, string $column, string $onDelete): void
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($column) {
            $blueprint->dropForeign([$column]);
        });

        Schema::table($table, function (Blueprint $blueprint) use ($column, $onDelete) {
            $foreign = $blueprint->foreign($column)->references('id')->on('topics');
            match ($onDelete) {
                'cascade' => $foreign->cascadeOnDelete(),
                'set null' => $foreign->nullOnDelete(),
                default => $foreign->restrictOnDelete(),
            };
        });
    }
};
