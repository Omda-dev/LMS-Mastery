<?php

namespace App\Models;

use App\Casts\PostgresTextArray;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChatLog extends Model
{
    use HasUuids;
    public const UPDATED_AT = null;

    protected $table = 'chat_logs';

    protected $fillable = [
        'request_id',
        'student_id',
        'thread_id',
        'model_version',
        'token_count',
        'latency_ms',
        'k_retrieval',
        'whether_cited',
        'cited_material_ids',
        'outcome',
    ];

    protected function casts(): array
    {
        return [
            'token_count' => 'integer',
            'latency_ms' => 'float',
            'k_retrieval' => 'integer',
            'whether_cited' => 'boolean',
            'cited_material_ids' => PostgresTextArray::class,
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }
}
