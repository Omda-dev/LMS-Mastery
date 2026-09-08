<?php

namespace App\Models;

use App\Enums\CrmSyncStatus;
use App\Enums\CrmSyncTrigger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CrmSyncRun extends Model
{
    protected $fillable = [
        'config_id',
        'trigger',
        'status',
        'dry_run',
        'processed_count',
        'success_count',
        'failure_count',
        'error',
        'started_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'trigger' => CrmSyncTrigger::class,
            'status' => CrmSyncStatus::class,
            'dry_run' => 'boolean',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function config(): BelongsTo
    {
        return $this->belongsTo(CrmSyncConfig::class, 'config_id');
    }

    public function records(): HasMany
    {
        return $this->hasMany(CrmSyncRunRecord::class, 'run_id');
    }
}
