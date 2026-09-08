<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudentProgress extends Model
{
    use HasUuids;

    protected $table = 'student_progress';

    protected $fillable = [
        'student_id',
        'diploma_id',
        'group_id',
        'current_module',
        'current_session',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'current_module' => 'integer',
            'current_session' => 'integer',
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id', 'id');
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class, 'group_id', 'id');
    }
}
