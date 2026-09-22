<?php

namespace App\Models;

use App\Enums\QuestionDifficulty;
use App\Enums\QuestionReviewAction;
use App\Enums\QuestionSource;
use App\Enums\QuestionStatus;
use App\Enums\QuestionType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Canonical-storage migration: `Question` is now backed by `question_bank`
 * (see migration 2026_09_22_114642_add_canonical_question_fields_to_question_bank_table),
 * not the legacy `questions` table. `questions` still exists and is untouched
 * — this Model simply no longer reads/writes it.
 *
 * `id` needs no change: HasUuids (via HasUniqueStringIds) already derives
 * getKeyType()/getIncrementing() from uniqueIds() dynamically, and always
 * generates its own UUID in PHP (Str::uuid7()) before insert rather than
 * relying on a DB-level default — so it behaves identically whether the
 * physical column is `uuid` (questions.id) or `text` (question_bank.id);
 * both hold the same UUID-string values.
 *
 * `content` is preserved as the model's public attribute (nothing else in
 * the app was ever taught a different name) and is bridged to the real
 * column, `question_bank.question_text`, via the content() accessor below.
 *
 * `ai_question_id` has no equivalent column on `question_bank` (the concept
 * doesn't apply once question_bank IS the AI-native table) — the AI Question
 * Bank identity is simply this row's own `id` (see
 * QuestionBankQuestionMapper/QuestionBankImporter, migrated in the same step
 * that added `id` to $fillable below).
 */
class Question extends Model
{
    use HasUuids;

    protected $table = 'question_bank';

    protected $fillable = [
        // Question-Bank-import identity migration: the AI service's own
        // question_bank.id (returned as the AI response item's `id`) IS the
        // canonical identity for an AI-generated question — there is no
        // separate ai_question_id column any more (see
        // QuestionBankQuestionMapper/QuestionBankImporter). Explicitly
        // fillable so Question::updateOrCreate(['id' => $aiId], $attrs)
        // preserves that exact id — HasUuids (via HasUniqueStringIds) only
        // ever generates a fresh one when `id` is left empty, so an
        // explicitly-provided value always wins. Human-facing controllers
        // never pass `id` through validated() input, so this does not open
        // any new HTTP-level mass-assignment surface.
        'id',
        'created_by',
        'topic_id',
        'brief_id',
        'type',
        'content',
        'options',
        'correct_answer',
        'source',
        'status',
        'difficulty',
        'mark',
        'default_points',
        'language',
        'generation_brief',
        'explanation',
        'reviewed_by',
        'reviewed_at',
        'rejection_reason',
    ];

    protected function casts(): array
    {
        return [
            // type/difficulty are NOT plain enum casts — see the accessor
            // methods below. A plain cast would throw a ValueError the
            // moment an AI-native row (type=mcq/essay/coding,
            // difficulty=normal — both real, currently-live values in
            // question_bank) is hydrated, since neither is a QuestionType/
            // QuestionDifficulty case.
            'status' => QuestionStatus::class,
            'source' => QuestionSource::class,
            'options' => 'array',
            'correct_answer' => 'array',
            // question_bank.mark is a real Postgres INTEGER (unlike the old
            // questions.mark, decimal(8,2)) — the cast must match the actual
            // column type or a fractional PHP value would be sent to
            // Postgres as an invalid integer literal. default_points
            // (NUMERIC(6,2), unchanged) remains the decimal-precision field.
            'mark' => 'integer',
            'default_points' => 'decimal:2',
            'reviewed_at' => 'datetime',
            // question_bank.created_by/reviewed_by are TEXT (holding a
            // Laravel users.id as its decimal-string form — see migration
            // 2026_09_10_000001's own docblock on why), where the old
            // questions.created_by/reviewed_by were native bigint columns
            // PDO auto-cast to PHP int. Cast explicitly here to preserve
            // that same int-typed public attribute.
            'created_by' => 'integer',
            'reviewed_by' => 'integer',
        ];
    }

    /**
     * Bridges the model's existing public `content` attribute to the real
     * column, `question_bank.question_text` — the rest of the app (e.g.
     * QuestionController, QuestionResource) keeps reading/writing
     * `$question->content` / `Question::create(['content' => ...])` exactly
     * as before.
     */
    protected function content(): Attribute
    {
        return Attribute::make(
            get: fn (mixed $value, array $attributes) => $attributes['question_text'] ?? null,
            set: fn (mixed $value) => ['question_text' => $value],
        );
    }

    /**
     * Read-side only normalization for the AI service's own difficulty
     * vocabulary. question_bank.difficulty's CHECK constraint accepts
     * easy/medium/normal/hard (widened in migration 2026_09_22_114642
     * specifically so the AI service's existing 'normal' writes keep
     * working); Laravel's QuestionDifficulty enum has no 'normal' case.
     * 'normal' is mapped to MEDIUM only when reading — a write always
     * stores whatever the caller actually set (a QuestionDifficulty enum
     * is stored as its own value; a raw string is stored as given, never
     * silently rewritten to 'normal'). The AI mapper is untouched.
     */
    protected function difficulty(): Attribute
    {
        return Attribute::make(
            get: function (mixed $value) {
                if ($value === null) {
                    return null;
                }

                return QuestionDifficulty::tryFrom($value === 'normal' ? 'medium' : $value);
            },
            set: fn (mixed $value) => $value instanceof QuestionDifficulty ? $value->value : $value,
        );
    }

    /**
     * Read-side only normalization for the AI service's own type
     * vocabulary. question_bank.type has no CHECK constraint, but the AI
     * service's own generation writes a coarse type (mcq/essay/coding/
     * true_false) with the actual canonical distinction carried in the
     * sibling `subtype` column instead — verified directly against the
     * live table (every existing row's subtype is already an exact
     * QuestionType case: single_choice, multiple_response, true_false,
     * numeric, short_answer, open_response, code). `type` is preferred
     * first so a value already written in Laravel's own canonical
     * vocabulary (once callers are migrated in a later step) is used
     * as-is; `subtype` is only the fallback for today's AI-native rows.
     * Resolves to null (never throws) if neither is recognized — the
     * AI mapper is untouched.
     */
    protected function type(): Attribute
    {
        return Attribute::make(
            get: function (mixed $value, array $attributes) {
                if ($value === null) {
                    return null;
                }

                return QuestionType::tryFrom($value)
                    ?? QuestionType::tryFrom((string) ($attributes['subtype'] ?? ''));
            },
            set: fn (mixed $value) => $value instanceof QuestionType ? $value->value : $value,
        );
    }

    protected static function booted(): void
    {
        static::saving(function (self $question): void {
            if ($question->isDirty('default_points') && ! $question->isDirty('mark') && $question->default_points !== null) {
                // question_bank.mark is INTEGER — only propagate a whole
                // value, so a fractional mark (e.g. 2.5, which grading
                // allows) is never silently rounded/truncated into `mark`.
                // default_points alone stays the authoritative,
                // full-precision value when it isn't a whole number.
                $normalized = (float) $question->default_points;
                if (floor($normalized) === $normalized) {
                    $question->mark = (int) $normalized;
                }
            }

            if ($question->isDirty('mark') && ! $question->isDirty('default_points') && $question->mark !== null) {
                $question->default_points = $question->mark;
            }

            // question_bank.answer is NOT NULL — an AI-service-required
            // column (see migration 2026_09_10_000001) with no equivalent
            // in Laravel's canonical column set (content/options/
            // correct_answer/etc. above). Nothing ever populated it before,
            // since the old questions table never had this column at all;
            // without this, every Question::create() would fail the NOT
            // NULL constraint outright. Derive a plain-text mirror of
            // correct_answer using the same flattening
            // normalizeAnswerKey() already provides for question_snapshot's
            // answer_key elsewhere, falling back to a raw JSON encoding for
            // the one shape it can't flatten (the compound CODE-question
            // structure) so this always produces a non-null value. Never
            // overwrites an already explicitly-set `answer`.
            if ($question->correct_answer !== null
                && ($question->isDirty('correct_answer') || ! $question->exists)
                && in_array($question->getAttribute('answer'), [null, ''], true)
            ) {
                $flat = self::normalizeAnswerKey($question->correct_answer);
                $question->setAttribute(
                    'answer',
                    $flat !== [] ? implode('; ', $flat) : (json_encode($question->correct_answer) ?: '')
                );
            }
        });
    }

    public function topic(): BelongsTo
    {
        return $this->belongsTo(Topic::class);
    }

    public function generationBrief(): BelongsTo
    {
        return $this->belongsTo(GenerationBrief::class, 'brief_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'created_by'
        );
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'reviewed_by'
        );
    }

    /**
     * question_versions.question_id now references question_bank(id)
     * (cascadeOnDelete preserved) — see migration
     * 2026_09_22_122116_migrate_question_domain_foreign_keys_to_question_bank,
     * which also bridged every pre-existing question_versions row's
     * question_id into question_bank under its original id. No relationship
     * code change was needed here: this hasMany already resolved correctly
     * once the physical FK target changed.
     */
    public function versions(): HasMany
    {
        return $this->hasMany(QuestionVersion::class);
    }

    /**
     * question_reviews.question_id now references question_bank(id) — same
     * migration as versions() above.
     */
    public function reviews(): HasMany
    {
        return $this->hasMany(QuestionReview::class);
    }

    /**
     * Editor-metadata source (product intent §5): the most recent
     * AI_GENERATED_QUESTION_EDITED audit row for this question, if any —
     * derived from the existing question_reviews history rather than a new
     * column. "Latest of many" so it stays eager-loadable in one extra query
     * (->with(['creator', 'reviewer', 'latestAiEdit.reviewer'])) instead of
     * N+1 per row in a list response (QuestionController::index(),
     * QuestionReviewController::index()).
     *
     * question_reviews.question_id now references question_bank(id) — same
     * migration as reviews() above.
     */
    public function latestAiEdit(): HasOne
    {
        // Deliberately NOT ->latestOfMany(): Eloquent's ofMany()/latestOfMany()
        // always also aggregates MAX($this->getKeyName()) as an internal
        // tiebreaker, and question_reviews' primary key is a UUID (HasUuids)
        // — Postgres has no MAX(uuid), so that call 500s. Instead this uses
        // the classic hasOne()+orderByDesc() "latest related row" pattern:
        // eager-loading a HasOne runs ONE query across every parent
        // (`WHERE question_id IN (...) ORDER BY reviewed_at DESC`), and
        // HasOne::match() keeps only the first row per question_id from that
        // ordered result — i.e. the latest one — with no N+1 and no UUID
        // aggregate involved.
        return $this->hasOne(QuestionReview::class)
            ->where('action', QuestionReviewAction::AI_GENERATED_QUESTION_EDITED->value)
            ->orderByDesc('reviewed_at');
    }

    /**
     * question_exposures.question_id now references question_bank(id) —
     * same migration as versions()/reviews() above. Note
     * DeterministicAssemblyService actually writes to a different table,
     * item_exposures (also migrated to question_bank(id) by the same
     * migration) — this question_exposures table/relation appears otherwise
     * unused by any live write path found in this codebase.
     */
    public function exposures(): HasMany
    {
        return $this->hasMany(QuestionExposure::class);
    }

    public function scopeEligibleForGraded(Builder $query): Builder
    {
        return $query->where('status', QuestionStatus::APPROVED->value);
    }

    /**
     * @param  mixed  $correctAnswer
     * @return list<string>
     */
    public static function normalizeAnswerKey(mixed $correctAnswer): array
    {
        if ($correctAnswer === null || $correctAnswer === '') {
            return [];
        }

        if (! is_array($correctAnswer)) {
            if (is_bool($correctAnswer)) {
                return [$correctAnswer ? 'true' : 'false'];
            }

            return [(string) $correctAnswer];
        }

        if (array_key_exists('correct', $correctAnswer)) {
            return self::normalizeAnswerKey($correctAnswer['correct']);
        }

        if (array_key_exists('model_answer', $correctAnswer)) {
            return self::normalizeAnswerKey($correctAnswer['model_answer']);
        }

        if (array_is_list($correctAnswer)) {
            return array_values(array_map(function ($value): string {
                if (is_bool($value)) {
                    return $value ? 'true' : 'false';
                }

                return (string) $value;
            }, $correctAnswer));
        }

        return [];
    }

    public function optionValues(): array
    {
        if (! is_array($this->options)) {
            return [];
        }

        return array_values($this->options);
    }

    /**
     * Generation-acceptance audit fix: this used to also treat
     * `status=draft AND source IN [ai, ai_generated]` as practice-eligible.
     * That combination was unreachable by any real code path before the
     * generation-acceptance workflow existed (the only writer of
     * source=ai, QuestionBankQuestionMapper, always wrote status=in_review)
     * — it was a speculative branch that never had real data. Direct AI
     * generation (DirectQuestionGenerationController) is now the first
     * production path that creates draft+ai rows, and there they mean "a
     * Question Bank draft awaiting the generating user's own
     * QuestionController::acceptGenerated() decision" — the opposite of
     * "safe to show a student right now". A question generation-accepted to
     * IN_REVIEW is likewise never eligible here (in_review was never in
     * this scope, before or after this fix).
     *
     * Only the two genuinely intentional statuses remain eligible:
     * APPROVED (normal governance) and PRACTICE (reserved for a future,
     * deliberate practice-only AI workflow — QuestionStatus::PRACTICE is
     * defined but not yet written anywhere; do not remove it).
     */
    public function scopeEligibleForPractice(Builder $query): Builder
    {
        return $query->whereIn('status', [QuestionStatus::APPROVED->value, QuestionStatus::PRACTICE->value]);
    }
}
