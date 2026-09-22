<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class SmartGroupPracticeExam extends Model
{
    use HasUuids;

    protected $fillable = [
        'group_id',
        'assessment_id',
        'source_assessment_id',
        'practice_exam_id',
        'group_aim',
        'status',
        'assigned_at',
    ];

    protected function casts(): array
    {
        return [
            'assigned_at' => 'datetime',
        ];
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(MasteryGroup::class, 'group_id');
    }

    /**
     * The paper itself, in the order the AI sent it.
     *
     * Deliberately not filtered by Question::eligibleForPractice(): these
     * questions are authorised by the exam's assignment to the student's
     * group, not by their standing in the shared question bank, where the AI
     * import leaves them as drafts.
     */
    public function questions(): BelongsToMany
    {
        return $this->belongsToMany(
            Question::class,
            'smart_group_practice_exam_questions',
            'practice_exam_id',
            'question_id',
        )->withPivot('position')->orderBy('position');
    }
}
