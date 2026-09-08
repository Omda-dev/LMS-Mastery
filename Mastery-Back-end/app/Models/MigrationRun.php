<?php

namespace App\Models;

use App\Enums\MigrationStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MigrationRun extends Model
{
    protected $fillable = [
        'source_system',
        'mode',
        'status',
        'dry_run',
        'rollback_metadata',
        'error',
        'started_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => MigrationStatus::class,
            'dry_run' => 'boolean',
            'rollback_metadata' => 'array',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function mappings(): HasMany
    {
        return $this->hasMany(MigrationMapping::class, 'run_id');
    }

    public function conflicts(): HasMany
    {
        return $this->hasMany(MigrationConflict::class, 'run_id');
    }
}
