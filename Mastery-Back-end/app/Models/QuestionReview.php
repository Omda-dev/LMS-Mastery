<?php

namespace App\Models;

use App\Enums\QuestionReviewAction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class QuestionReview extends Model
{
    use \Illuminate\Database\Eloquent\Concerns\HasUuids;

    protected $fillable = [
        'question_id',
        'reviewer_id',
        'action',
        'from_status',
        'to_status',
        'comment',
        'reviewed_at',
    ];

    protected function casts(): array
    {
        return [
            'action' => QuestionReviewAction::class,
            'reviewed_at' => 'datetime',
        ];
    }

    public function question(): BelongsTo
    {
        return $this->belongsTo(Question::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }
}
