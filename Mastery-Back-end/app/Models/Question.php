<?php

namespace App\Models;

use App\Enums\QuestionDifficulty;
use App\Enums\QuestionSource;
use App\Enums\QuestionStatus;
use App\Enums\QuestionType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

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

    public function scopeEligibleForPractice(Builder $query): Builder
    {
        return $query->where(function (Builder $inner) {
            $inner->whereIn('status', [QuestionStatus::APPROVED->value, QuestionStatus::PRACTICE->value])
                ->orWhere(function (Builder $aiDraft) {
                    $aiDraft->where('status', QuestionStatus::DRAFT->value)
                        ->whereIn('source', [
                            QuestionSource::AI->value,
                            QuestionSource::AI_GENERATED->value,
                        ]);
                });
        });
    }
}
