<?php

namespace App\Models;

use App\Enums\QuestionDifficulty;
use App\Enums\QuestionReviewAction;
use App\Enums\QuestionSource;
use App\Enums\QuestionStatus;
use App\Enums\QuestionType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Question extends Model
{
    use HasUuids;

    protected $fillable = [
        'created_by',
        'topic_id',
        'brief_id',
        // Links a canonical question to the AI Question Bank row it was imported
        // from (nullable + unique — see migration 2026_09_10_000002). Import
        // idempotency is keyed on this column.
        'ai_question_id',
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
            'type' => QuestionType::class,
            'status' => QuestionStatus::class,
            'source' => QuestionSource::class,
            'difficulty' => QuestionDifficulty::class,
            'options' => 'array',
            'correct_answer' => 'array',
            'mark' => 'decimal:2',
            'default_points' => 'decimal:2',
            'reviewed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $question): void {
            if ($question->isDirty('default_points') && ! $question->isDirty('mark') && $question->default_points !== null) {
                $question->mark = $question->default_points;
            }

            if ($question->isDirty('mark') && ! $question->isDirty('default_points') && $question->mark !== null) {
                $question->default_points = $question->mark;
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
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function versions(): HasMany
    {
        return $this->hasMany(QuestionVersion::class);
    }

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
