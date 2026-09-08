<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AssessmentFormQuestion extends Model
{
    use HasUuids;

    protected $fillable = ['form_id', 'question_id', 'position', 'option_order', 'question_snapshot', 'points'];

    protected $casts = ['option_order' => 'array', 'question_snapshot' => 'array', 'points' => 'decimal:2'];

    public function form(): BelongsTo
    {
        return $this->belongsTo(AssessmentForm::class, 'form_id');
    }

    public function question(): BelongsTo
    {
        return $this->belongsTo(Question::class);
    }

    public function answers(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(AttemptAnswer::class);
    }
}
