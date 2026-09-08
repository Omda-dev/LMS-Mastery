<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MigrationMapping extends Model
{
    protected $fillable = [
        'run_id',
        'entity_type',
        'external_id',
        'local_table',
        'local_id',
        'status',
    ];

    public function run(): BelongsTo
    {
        return $this->belongsTo(MigrationRun::class, 'run_id');
    }

    public function conflicts(): HasMany
    {
        return $this->hasMany(MigrationConflict::class, 'mapping_id');
    }
}
