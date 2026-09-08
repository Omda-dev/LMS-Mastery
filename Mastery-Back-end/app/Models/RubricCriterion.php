<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RubricCriterion extends Model
{
    use \Illuminate\Database\Eloquent\Concerns\HasUuids;

    protected $fillable = [
        'rubric_id',
        'name',
        'description',
        'max_marks',
        'weight',
        'position',
    ];

    protected function casts(): array
    {
        return [
            'max_marks' => 'decimal:2',
            'weight' => 'decimal:4',
        ];
    }

    public function rubric(): BelongsTo
    {
        return $this->belongsTo(Rubric::class);
    }

    public function grades(): HasMany
    {
        return $this->hasMany(
            AttemptAnswerCriterion::class,
            'rubric_criterion_id'
        );
    }
}