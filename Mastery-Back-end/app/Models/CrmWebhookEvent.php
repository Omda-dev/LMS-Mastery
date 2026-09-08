<?php

namespace App\Models;

use App\Enums\CrmWebhookStatus;
use Illuminate\Database\Eloquent\Model;

class CrmWebhookEvent extends Model
{
    protected $fillable = [
        'event_id',
        'event_type',
        'status',
        'payload',
        'processed_at',
        'error',
    ];

    protected function casts(): array
    {
        return [
            'status' => CrmWebhookStatus::class,
            'payload' => 'array',
            'processed_at' => 'datetime',
        ];
    }
}
