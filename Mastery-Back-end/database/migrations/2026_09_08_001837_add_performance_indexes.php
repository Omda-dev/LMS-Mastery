<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Performance indexes to speed up the most frequent queries:
 *  - personal_access_tokens.token → used on every authenticated request by Sanctum
 *  - personal_access_tokens.tokenable → list tokens for a user
 *  - learning_materials.uploaded_by → instructor materials filter
 *  - learning_materials.status → filter by indexed/processing/etc.
 *  - academic_nodes.level → diploma/session/course filters
 *  - model_has_roles / model_has_permissions → Spatie permission lookups
 */
return new class extends Migration
{
    public function up(): void
    {
        // Sanctum token lookup — most critical, happens on every request
        if (Schema::hasTable('personal_access_tokens')) {
            Schema::table('personal_access_tokens', function (Blueprint $table) {
                if (! $this->hasIndex('personal_access_tokens', 'pat_token_idx')) {
                    $table->index('token', 'pat_token_idx');
                }
                if (! $this->hasIndex('personal_access_tokens', 'pat_tokenable_idx')) {
                    $table->index(['tokenable_type', 'tokenable_id'], 'pat_tokenable_idx');
                }
            });
        }

        // Learning materials — instructor home page query
        if (Schema::hasTable('learning_materials')) {
            Schema::table('learning_materials', function (Blueprint $table) {
                if (! $this->hasIndex('learning_materials', 'lm_uploaded_by_idx')) {
                    $table->index('uploaded_by', 'lm_uploaded_by_idx');
                }
                if (! $this->hasIndex('learning_materials', 'lm_status_idx')) {
                    $table->index('status', 'lm_status_idx');
                }
                if (! $this->hasIndex('learning_materials', 'lm_diploma_node_idx')) {
                    $table->index('diploma_node_id', 'lm_diploma_node_idx');
                }
                if (! $this->hasIndex('learning_materials', 'lm_session_node_idx')) {
                    $table->index('session_node_id', 'lm_session_node_idx');
                }
            });
        }

        // Academic nodes — instructor scope / structure queries
        if (Schema::hasTable('academic_nodes')) {
            Schema::table('academic_nodes', function (Blueprint $table) {
                if (! $this->hasIndex('academic_nodes', 'an_level_idx')) {
                    $table->index('level', 'an_level_idx');
                }
                if (! $this->hasIndex('academic_nodes', 'an_parent_idx')) {
                    $table->index('parent_id', 'an_parent_idx');
                }
            });
        }

        // Spatie model_has_roles — loaded on every authenticated request
        if (Schema::hasTable('model_has_roles')) {
            Schema::table('model_has_roles', function (Blueprint $table) {
                if (! $this->hasIndex('model_has_roles', 'mhr_model_idx')) {
                    $table->index(['model_type', 'model_id'], 'mhr_model_idx');
                }
            });
        }

        // Spatie model_has_permissions
        if (Schema::hasTable('model_has_permissions')) {
            Schema::table('model_has_permissions', function (Blueprint $table) {
                if (! $this->hasIndex('model_has_permissions', 'mhp_model_idx')) {
                    $table->index(['model_type', 'model_id'], 'mhp_model_idx');
                }
            });
        }
    }

    public function down(): void
    {
        Schema::table('personal_access_tokens', fn(Blueprint $t) => $t->dropIndexIfExists('pat_token_idx'));
        Schema::table('personal_access_tokens', fn(Blueprint $t) => $t->dropIndexIfExists('pat_tokenable_idx'));
        Schema::table('learning_materials', fn(Blueprint $t) => $t->dropIndexIfExists('lm_uploaded_by_idx'));
        Schema::table('learning_materials', fn(Blueprint $t) => $t->dropIndexIfExists('lm_status_idx'));
        Schema::table('learning_materials', fn(Blueprint $t) => $t->dropIndexIfExists('lm_diploma_node_idx'));
        Schema::table('learning_materials', fn(Blueprint $t) => $t->dropIndexIfExists('lm_session_node_idx'));
        Schema::table('academic_nodes', fn(Blueprint $t) => $t->dropIndexIfExists('an_level_idx'));
        Schema::table('academic_nodes', fn(Blueprint $t) => $t->dropIndexIfExists('an_parent_idx'));
        Schema::table('model_has_roles', fn(Blueprint $t) => $t->dropIndexIfExists('mhr_model_idx'));
        Schema::table('model_has_permissions', fn(Blueprint $t) => $t->dropIndexIfExists('mhp_model_idx'));
    }

    private function hasIndex(string $table, string $indexName): bool
    {
        try {
            $indexes = \Illuminate\Support\Facades\DB::select(
                "SELECT indexname FROM pg_indexes WHERE tablename = ? AND indexname = ?",
                [$table, $indexName]
            );
            return count($indexes) > 0;
        } catch (\Throwable) {
            return false;
        }
    }
};
