<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CrmSyncConfig extends Model
{
    protected $fillable = [
        'entity_type',
        'schedule',
        'is_enabled',
        'configuration',
        'last_run_at',
    ];

    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'configuration' => 'array',
            'last_run_at' => 'datetime',
        ];
    }

    public function runs(): HasMany
    {
        return $this->hasMany(CrmSyncRun::class, 'config_id');
    }
}
