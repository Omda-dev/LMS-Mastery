<?php

namespace App\Models;

use App\Enums\AttemptState;
use App\Enums\ResultStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Attempt extends Model
{
    use \Illuminate\Database\Eloquent\Concerns\HasUuids;

    protected $fillable = [
        'assessment_id',
        'form_id',
        'student_id',
        'started_at',
        'expires_at',
        'submitted_at',
        'state',
        'score',
        'result_status',
        'result_selection',
        'released_at',
        'attempt_number',
        'last_saved_at',
        'auto_submitted_at',
        'selected_for_result',
        'item_order_snapshot',
        'form_version',
        'assessment_form_id',
        'graded_at',
    ];

    protected function casts(): array
    {
        return [
            'state' => AttemptState::class,
            'result_status' => ResultStatus::class,
            'started_at' => 'datetime',
            'expires_at' => 'datetime',
            'submitted_at' => 'datetime',
            'released_at' => 'datetime',
            'last_saved_at' => 'datetime',
            'auto_submitted_at' => 'datetime',
            'graded_at' => 'datetime',
            'item_order_snapshot' => 'array',
            'selected_for_result' => 'boolean',
            'score' => 'decimal:2',
        ];
    }

    public function assessment(): BelongsTo
    {
        return $this->belongsTo(Assessment::class);
    }

    public function form(): BelongsTo
    {
        return $this->belongsTo(
            AssessmentForm::class,
            'form_id'
        );
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function answers(): HasMany
    {
        return $this->hasMany(AttemptAnswer::class);
    }

    public function resultRelease(): HasOne
    {
        return $this->hasOne(AssessmentResultRelease::class, 'attempt_id');
    }

    public function isInProgress(): bool
    {
        return $this->state === AttemptState::IN_PROGRESS;
    }
}
