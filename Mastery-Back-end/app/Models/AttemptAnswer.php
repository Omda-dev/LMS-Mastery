<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Enums\GradingStatus;
use App\Enums\GradingSource;
use App\Enums\QuestionType;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AttemptAnswer extends Model
{
    use \Illuminate\Database\Eloquent\Concerns\HasUuids;

    protected $fillable = [
        'attempt_id',
        'form_item_id',
        'assessment_form_question_id',
        'question_version_id',
        'answer',
        'grading_status',
        'grading_source',
        'marks_awarded',
        'graded_at',
        'graded_by',
        'feedback',
        'execution_result',
    ];

    protected function casts(): array
    {
        return [
            'answer' => 'array',
            'grading_status' => GradingStatus::class,
            'grading_source' => GradingSource::class,
            'marks_awarded' => 'decimal:2',
            'graded_at' => 'datetime',
            'execution_result' => 'array',
        ];
    }

    public function attempt(): BelongsTo
    {
        return $this->belongsTo(Attempt::class);
    }
    public function masteryEvidences(): HasMany
    {
        return $this->hasMany(
            MasteryEvidence::class
        );
    }
    public function formItem(): BelongsTo
    {
        return $this->belongsTo(FormItem::class);
    }

    public function assessmentFormQuestion(): BelongsTo
    {
        return $this->belongsTo(AssessmentFormQuestion::class);
    }

    public function questionVersion(): BelongsTo
    {
        return $this->belongsTo(QuestionVersion::class);
    }

    public function grader(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'graded_by'
        );
    }

    public function criteria(): HasMany
    {
        return $this->hasMany(
            AttemptAnswerCriterion::class,
            'attempt_answer_id'
        );
    }

    public function gradeProposals(): HasMany
    {
        return $this->hasMany(
            GradeProposal::class,
            'attempt_answer_id'
        );
    }

    /**
     * AI-assisted grading integration: the ONE authoritative maximum mark
     * source, per the redesign's explicit invariant — assessment_form_questions.points,
     * never the legacy live-Question.mark path GradingService::marks() still
     * prefers first (see that method's own docblock/audit finding). Null
     * only for the legacy FormItem/QuestionVersion delivery path, which has
     * no per-form points column at all — callers must skip any bound check
     * in that case rather than inventing a limit.
     */
    public function authoritativeMaxMark(): ?float
    {
        if (! $this->assessmentFormQuestion) {
            return null;
        }

        return (float) (
            $this->assessmentFormQuestion->points
            ?? data_get($this->assessmentFormQuestion->question_snapshot, 'marks')
            ?? 0
        );
    }

    /**
     * The delivered question type for this answer — same snapshot-first,
     * live-fallback precedence GradingService::questionType() already uses,
     * extracted here so it can be reused by AI-eligibility checks without
     * duplicating the logic.
     */
    public function deliveredQuestionType(): ?QuestionType
    {
        if ($this->questionVersion?->type instanceof QuestionType) {
            return $this->questionVersion->type;
        }

        $type = $this->assessmentFormQuestion?->question_snapshot['type'] ?? null;

        return is_string($type) ? QuestionType::tryFrom($type) : null;
    }
}
