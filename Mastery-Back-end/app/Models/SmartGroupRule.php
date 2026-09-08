<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SmartGroupRule extends Model
{
    use \Illuminate\Database\Eloquent\Concerns\HasUuids;

    protected $fillable = [
        'group_id',
        'version',
        'rule_definition',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'rule_definition' => 'array',
            'is_active' => 'boolean',
        ];
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(MasteryGroup::class, 'group_id');
    }
}