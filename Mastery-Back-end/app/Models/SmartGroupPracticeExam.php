<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SmartGroupPracticeExam extends Model
{
    use HasUuids;

    protected $fillable = [
        'group_id',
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
}
