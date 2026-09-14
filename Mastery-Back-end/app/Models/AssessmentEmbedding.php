<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class AssessmentEmbedding extends Model
{
    use HasUuids;

    protected $fillable = [
        'assessment_id',
        'assessment_type',
        'diploma_id',
        'module_id',
        'session_id',
        'content_chunk',
        'metadata',
        'embedding',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
        ];
    }
}
