<?php

namespace App\Models;

use App\Enums\ResultReleaseModeEnum;
use App\Enums\ResultReleaseStatusEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AssessmentResultRelease extends Model
{
    use \Illuminate\Database\Eloquent\Concerns\HasUuids;

    protected $fillable = [
        'assessment_id',
        'attempt_id',
        'release_mode',
        'status',
        'scheduled_at',
        'released_by',
        'released_at',
    ];

    protected function casts(): array
    {
        return [
            'release_mode' => ResultReleaseModeEnum::class,
            'status' => ResultReleaseStatusEnum::class,
            'released_at' => 'datetime',
            'scheduled_at' => 'datetime',
        ];
    }

    public function assessment(): BelongsTo
    {
        return $this->belongsTo(Assessment::class);
    }

    public function attempt(): BelongsTo
    {
        return $this->belongsTo(Attempt::class);
    }

    public function releaser(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'released_by'
        );
    }
}
