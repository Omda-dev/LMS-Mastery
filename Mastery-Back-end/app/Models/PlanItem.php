<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PlanItem extends Model
{
    use HasUuids;

    protected $fillable = [
        'plan_id',
        'topic_id',
        'scheduled_date',
        'status',
    ];

    protected $casts = [
        'scheduled_date' => 'date',
    ];

    public function plan(): BelongsTo
    {
        return $this->belongsTo(
            RevisionPlan::class,
            'plan_id'
        );
    }

    public function topic(): BelongsTo
    {
        return $this->belongsTo(Topic::class);
    }
}