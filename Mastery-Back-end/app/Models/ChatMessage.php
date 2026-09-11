<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChatMessage extends Model
{
    use HasUuids;
    public const UPDATED_AT = null;

    protected $table = 'chat_messages';

    protected $fillable = [
        'student_id',
        'thread_id',
        'group_id',
        'role',
        'content',
        'messages',
    ];

    protected function casts(): array
    {
        return [
            'messages' => 'array',
        ];
    }
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }
}
