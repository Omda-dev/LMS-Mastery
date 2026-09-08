<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Document extends Model
{
    use HasUuids;

    protected $fillable = [
        'title',
        'file_path',
        'file_hash',
        'file_mime',
        'release_date',
        'session_num',
        'uploaded_by',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'release_date' => 'date',
            'session_num' => 'integer',
        ];
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
