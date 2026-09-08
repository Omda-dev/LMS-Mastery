<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiDocument extends Model
{
    use HasUuids;

    protected $table = 'documents';

    protected $fillable = [
        'diploma_id',
        'module_id',
        'session_id',
        'source_file',
        'file_type',
        'content_type',
        'status',
        'release_date',
        'content',
        'metadata',
        'file_hash',
        'session_num',
        'embedding',
    ];

    protected function casts(): array
    {
        return [
            'release_date' => 'date',
            'metadata' => 'array',
        ];
    }


    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
