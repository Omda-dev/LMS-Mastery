<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AssemblyRun extends Model
{
    use \Illuminate\Database\Eloquent\Concerns\HasUuids;

    protected $fillable = [
        'assessment_id',
        'delivery_scope_id',
        'deterministic_seed',
        'seed',
        'started_by',
        'requested_forms',
        'status',
        'validation_result',
        'failure_details',
    ];

    protected function casts(): array
    {
        return [
            'validation_result' => 'array',
            'failure_details' => 'array',
        ];
    }

    public function assessment(): BelongsTo
    {
        return $this->belongsTo(Assessment::class);
    }
}
