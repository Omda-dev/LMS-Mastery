<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase UX-3B: physical schema cleanup for the two product concepts UX-2
 * already removed from every active read/write path — Assessment Blueprint
 * "Topic Weight" and "Personalize per Student". UX-2 established (and this
 * phase re-confirmed) that neither column has any remaining active
 * production dependency; only migration history, the UX-2 transitional
 * compatibility shim (removed alongside this migration in UX-3C), and
 * test/demo fixtures referenced them.
 *
 * Explicitly OUT of scope: `session_topic.weight_percentage` (added by
 * 2026_08_25_000003_add_topic_taxonomy_structure.php) is a different,
 * unrelated academic-taxonomy weighting feature on a different table and
 * must not be touched here.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('assessment_blueprint_rows', 'weight_percentage')) {
            Schema::table('assessment_blueprint_rows', function (Blueprint $table) {
                $table->dropColumn('weight_percentage');
            });
        }

        if (Schema::hasColumn('assessments', 'personalization_enabled')) {
            Schema::table('assessments', function (Blueprint $table) {
                $table->dropColumn('personalization_enabled');
            });
        }
    }

    public function down(): void
    {
        // Historically created by 2026_08_24_000002_add_blueprints_forms_and_exposure.php
        // as `$table->decimal('weight_percentage', 5, 2);` — NOT NULL, no default.
        if (! Schema::hasColumn('assessment_blueprint_rows', 'weight_percentage')) {
            Schema::table('assessment_blueprint_rows', function (Blueprint $table) {
                $table->decimal('weight_percentage', 5, 2)->nullable();
            });

            // A straight NOT-NULL-with-no-default add fails on a non-empty
            // table (this migration may be rolled back with real rows
            // already present, unlike its original first run against an
            // empty table). Backfill with the same harmless placeholder the
            // now-removed UX-2 compatibility shim used, then tighten the
            // constraint so the column ends up byte-for-byte identical to
            // its original historical definition either way.
            DB::table('assessment_blueprint_rows')->whereNull('weight_percentage')->update(['weight_percentage' => 0]);

            if (DB::getDriverName() === 'pgsql') {
                DB::statement('ALTER TABLE assessment_blueprint_rows ALTER COLUMN weight_percentage SET NOT NULL');
            } else {
                Schema::table('assessment_blueprint_rows', function (Blueprint $table) {
                    $table->decimal('weight_percentage', 5, 2)->nullable(false)->change();
                });
            }
        }

        // Historically created by 2026_08_19_125007_create_assessments_table.php
        // (and re-affirmed idempotently by 2026_08_24_000002_...) as
        // `$table->boolean('personalization_enabled')->default(false);`.
        // A NOT-NULL column with a DEFAULT can be added to a non-empty
        // Postgres table in one step, so no backfill step is needed here.
        if (! Schema::hasColumn('assessments', 'personalization_enabled')) {
            Schema::table('assessments', function (Blueprint $table) {
                $table->boolean('personalization_enabled')->default(false);
            });
        }
    }
};
