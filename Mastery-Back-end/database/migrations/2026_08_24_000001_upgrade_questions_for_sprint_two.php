<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE questions DROP CONSTRAINT IF EXISTS questions_type_check');
            DB::statement('ALTER TABLE questions DROP CONSTRAINT IF EXISTS questions_status_check');
            DB::statement('ALTER TABLE questions DROP CONSTRAINT IF EXISTS questions_difficulty_check');
            DB::statement('ALTER TABLE questions DROP CONSTRAINT IF EXISTS questions_language_check');
            DB::statement('ALTER TABLE questions DROP CONSTRAINT IF EXISTS questions_source_check');
        } elseif (Schema::hasColumn('questions', 'type')) {
            Schema::table('questions', function (Blueprint $table) {
                $table->string('type')->nullable()->change();
                $table->string('status')->default('draft')->change();
            });
        }

        if (Schema::hasColumn('questions', 'type')) {
            DB::table('questions')->where('type', 'multiple_choice')->update(['type' => 'single_choice']);
            DB::table('questions')->where('type', 'coding')->update(['type' => 'code']);
            DB::table('questions')->where('type', 'essay')->update(['type' => 'short_answer']);
        }

        DB::table('questions')->where('status', 'pending_review')->update(['status' => 'in_review']);
        DB::table('questions')->where('status', 'archived')->update(['status' => 'retired']);

        $questionColumns = [
            'type' => fn (Blueprint $table) => $table->string('type')->nullable(),
            'difficulty' => fn (Blueprint $table) => $table->string('difficulty', 16)->nullable(),
            'language' => fn (Blueprint $table) => $table->string('language', 8)->nullable(),
            'source' => fn (Blueprint $table) => $table->string('source', 32)->nullable(),
            'generation_brief' => fn (Blueprint $table) => $table->text('generation_brief')->nullable(),
            'content' => fn (Blueprint $table) => $table->text('content')->nullable(),
            'options' => fn (Blueprint $table) => $table->json('options')->nullable(),
            'correct_answer' => fn (Blueprint $table) => $table->json('correct_answer')->nullable(),
            'explanation' => fn (Blueprint $table) => $table->text('explanation')->nullable(),
            'default_points' => fn (Blueprint $table) => $table->decimal('default_points', 6, 2)->nullable(),
            'created_by' => fn (Blueprint $table) => $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete(),
            'reviewed_by' => fn (Blueprint $table) => $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete(),
            'reviewed_at' => fn (Blueprint $table) => $table->timestamp('reviewed_at')->nullable(),
            'rejection_reason' => fn (Blueprint $table) => $table->text('rejection_reason')->nullable(),
        ];

        foreach ($questionColumns as $column => $definition) {
            if (! Schema::hasColumn('questions', $column)) {
                Schema::table('questions', $definition);
            }
        }

        $this->ensureIndex('questions', 'questions_difficulty_status_index', ['difficulty', 'status']);
        $this->ensureIndex('questions', 'questions_source_status_index', ['source', 'status']);

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE questions ADD CONSTRAINT questions_type_check CHECK (type IS NULL OR type IN ('single_choice', 'multiple_response', 'true_false', 'short_answer', 'numeric', 'code', 'open_response'))");
            DB::statement("ALTER TABLE questions ADD CONSTRAINT questions_status_check CHECK (status IN ('draft', 'review', 'in_review', 'approved', 'rejected', 'archived', 'retired'))");
            DB::statement("ALTER TABLE questions ADD CONSTRAINT questions_difficulty_check CHECK (difficulty IS NULL OR difficulty IN ('easy', 'medium', 'hard'))");
            DB::statement("ALTER TABLE questions ADD CONSTRAINT questions_language_check CHECK (language IS NULL OR language IN ('en', 'ar'))");
            DB::statement("ALTER TABLE questions ADD CONSTRAINT questions_source_check CHECK (source IS NULL OR source IN ('human', 'ai', 'human_authored', 'ai_generated'))");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE questions DROP CONSTRAINT IF EXISTS questions_type_check');
            DB::statement('ALTER TABLE questions DROP CONSTRAINT IF EXISTS questions_status_check');
            DB::statement('ALTER TABLE questions DROP CONSTRAINT IF EXISTS questions_difficulty_check');
            DB::statement('ALTER TABLE questions DROP CONSTRAINT IF EXISTS questions_language_check');
            DB::statement('ALTER TABLE questions DROP CONSTRAINT IF EXISTS questions_source_check');
        }
    }

    private function ensureIndex(string $table, string $index, array $columns): void
    {
        $sm = Schema::getConnection()->getSchemaBuilder();
        $indexes = method_exists($sm, 'getIndexes') ? collect($sm->getIndexes($table))->pluck('name') : collect();

        if ($indexes->contains($index)) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($columns) {
            $blueprint->index($columns);
        });
    }
};
