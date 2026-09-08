<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FormItem extends Model
{
    use \Illuminate\Database\Eloquent\Concerns\HasUuids;

    protected $fillable = [
        'form_id',
        'question_version_id',
        'position',
        'option_order_seed',
    ];

    public function form(): BelongsTo
    {
        return $this->belongsTo(
            AssessmentForm::class,
            'form_id'
        );
    }

    public function questionVersion(): BelongsTo
    {
        return $this->belongsTo(
            QuestionVersion::class
        );
    }
}