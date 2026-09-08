<?php

namespace App\Models;

use App\Enums\QuestionType;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AssessmentBlueprintTypeCount extends Model
{
    use HasUuids;

    protected $fillable = ['blueprint_id', 'question_type', 'item_count'];

    protected $casts = ['question_type' => QuestionType::class];

    public function blueprint(): BelongsTo
    {
        return $this->belongsTo(AssessmentBlueprint::class, 'blueprint_id');
    }
}
