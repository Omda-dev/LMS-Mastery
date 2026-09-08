<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CrmSyncRunRecord extends Model
{
    protected $fillable = [
        'run_id',
        'entity_type',
        'external_id',
        'action',
        'status',
        'payload',
        'error',
    ];

    protected function casts(): array
    {
        return ['payload' => 'array'];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(CrmSyncRun::class, 'run_id');
    }
}
