<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AssistantLog extends Model
{
    use HasUuids;

    protected $fillable = [
        'student_id',
        'cited',
        'latency_ms',
    ];

    protected $casts = [
        'cited' => 'boolean',
        'latency_ms' => 'integer',
    ];

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }
}