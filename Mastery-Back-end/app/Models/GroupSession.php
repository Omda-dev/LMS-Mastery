<?php

namespace App\Models;

use App\Enums\InstructorSessionStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GroupSession extends Model
{
    use HasUuids;

    protected $fillable = [
        'group_id',
        'course_session_id',
        'instructor_status',
        'ended_at',
        'ended_by',
    ];

    protected function casts(): array
    {
        return [
            'instructor_status' => InstructorSessionStatus::class,
            'ended_at' => 'datetime',
        ];
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    public function courseSession(): BelongsTo
    {
        return $this->belongsTo(CourseSession::class, 'course_session_id');
    }

    public function endedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ended_by');
    }
}
