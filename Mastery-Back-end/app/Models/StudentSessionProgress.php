<?php

namespace App\Models;

use App\Enums\StudentSessionStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudentSessionProgress extends Model
{
    use HasUuids;

    protected $table = 'student_session_progress';

    protected $fillable = [
        'student_id',
        'group_id',
        'course_session_id',
        'status',
        'started_at',
        'completed_at',
        'last_watched_position',
        'last_watched_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => StudentSessionStatus::class,
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'last_watched_at' => 'datetime',
            'last_watched_position' => 'integer',
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    public function courseSession(): BelongsTo
    {
        return $this->belongsTo(CourseSession::class, 'course_session_id');
    }
}
