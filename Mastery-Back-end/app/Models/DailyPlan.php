<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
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
}
