<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BreakLog extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'break_logs';

    protected $fillable = [
        'student_id',
        'question',
        'result',
        'context',
        'refusal_category',
    ];

    protected function casts(): array
    {
        return [
            'context' => 'array',
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }
}
