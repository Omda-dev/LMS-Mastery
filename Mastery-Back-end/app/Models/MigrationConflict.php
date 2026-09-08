<?php

namespace App\Models;

use App\Enums\ConflictStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MigrationConflict extends Model
{
    protected $fillable = [
        'run_id',
        'mapping_id',
        'entity_type',
        'external_id',
        'status',
        'source_value',
        'local_value',
        'reason',
        'resolution',
    ];

    protected function casts(): array
    {
        return [
            'status' => ConflictStatus::class,
            'source_value' => 'array',
            'local_value' => 'array',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(MigrationRun::class, 'run_id');
    }

    public function mapping(): BelongsTo
    {
        return $this->belongsTo(MigrationMapping::class, 'mapping_id');
    }
}
