<?php

namespace App\Models;

use App\Enums\DifficultyEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BlueprintDifficultyRule extends Model
{
    use \Illuminate\Database\Eloquent\Concerns\HasUuids;

    protected $fillable = [
        'blueprint_id',
        'difficulty',
        'question_count',
    ];

    protected function casts(): array
    {
        return [
            'difficulty' => DifficultyEnum::class,
            'question_count' => 'integer',
        ];
    }

    public function blueprint(): BelongsTo
    {
        return $this->belongsTo(Blueprint::class);
    }
}
