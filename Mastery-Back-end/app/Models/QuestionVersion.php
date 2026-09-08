<?php

namespace App\Models;

use App\Enums\QuestionType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class QuestionVersion extends Model
{
    use \Illuminate\Database\Eloquent\Concerns\HasUuids;

    protected $fillable = [
        'question_id',
        'version',
        'type',
        'answer_key',
        'rubric_id',
        'configuration',
        'provenance_hash',
    ];

    protected function casts(): array
    {
        return [
            'type' => QuestionType::class,
            'answer_key' => 'array',
            'configuration' => 'array',
        ];
    }

    public function question(): BelongsTo
    {
        return $this->belongsTo(Question::class);
    }

    public function rubric(): BelongsTo
    {
        return $this->belongsTo(Rubric::class);
    }

    public function options(): HasMany
    {
        return $this->hasMany(
            QuestionOption::class
        );
    }
}
