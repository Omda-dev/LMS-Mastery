<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DailyPlanItem extends Model
{
    use HasUuids;

    protected $fillable = [
        'plan_id',
        'scheduled_date',
        'module_id',
        'activity_type',
        'duration_minutes',
        'priority',
        'reason',
        'source_exam_id',
        'generated_practice_exam_id',
        'status',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'scheduled_date' => 'date',
            'completed_at' => 'datetime',
            'module_id' => 'integer',
            'duration_minutes' => 'integer',
            'priority' => 'integer',
        ];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(DailyPlan::class, 'plan_id');
    }
}
