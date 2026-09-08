<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ChatbotSession extends Model
{
    protected $table = 'sessions_chatbot';

    protected $primaryKey = 'session_id';

    protected $keyType = 'string';

    public $incrementing = false;

    public const CREATED_AT = 'created_at';
    public const UPDATED_AT = 'updated_at';

    protected $fillable = [
        'student_id',
        'diploma_id',
        'group_id',
        'module_id',
        'session_id',
        'session_name',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'module_id' => 'integer',
            'metadata' => 'array',
            'updated_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }
}
