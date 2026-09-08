<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GenerationBrief extends Model
{
    use \Illuminate\Database\Eloquent\Concerns\HasUuids;

    protected $fillable = [
        'model_version',
        'input',
        'configuration',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'input' => 'array',
            'configuration' => 'array',
        ];
    }

    public function questions(): HasMany
    {
        return $this->hasMany(Question::class, 'brief_id');
    }
}
