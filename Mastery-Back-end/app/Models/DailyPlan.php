<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DailyPlan extends Model
{
    use HasUuids;

    protected $fillable = [
        'student_id',
        'plan_date',
        'capacity_minutes',
        'total_minutes',
        'status',
        'ai_rationale',
        'priority_budgets',
    ];

    protected function casts(): array
    {
        return [
            'plan_date' => 'date',
            'capacity_minutes' => 'integer',
            'total_minutes' => 'integer',
            'priority_budgets' => 'array',
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(DailyPlanItem::class, 'plan_id');
    }

    /**
     * Questions the AI generated for this specific day.
     *
     * Their assignment to this plan is what authorises showing them, which is
     * why they are reachable at all: they sit at status=draft, and the practice
     * player rightly refuses drafts, because the Question Bank uses the same
     * status for a generated question still awaiting its author's acceptance.
     */
    public function practiceQuestions(): BelongsToMany
    {
        return $this->belongsToMany(
            Question::class,
            'daily_plan_practice_questions',
            'plan_id',
            'question_id',
        )->withPivot(['priority', 'position'])->orderBy('priority')->orderBy('position');
    }
}
