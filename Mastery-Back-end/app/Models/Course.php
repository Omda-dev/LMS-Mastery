<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Course extends Model
{
    use \Illuminate\Database\Eloquent\Concerns\HasUuids;

    protected $fillable = [
        'diploma_id',
        'academic_node_id',
        'crm_external_id',
        'name',
        'source_system',
        'is_active',
        'last_synced_at',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'last_synced_at' => 'datetime',
        ];
    }

    public function diploma(): BelongsTo
    {
        return $this->belongsTo(Diploma::class);
    }

    public function academicNode(): BelongsTo
    {
        return $this->belongsTo(AcademicNode::class);
    }

    public function rounds(): HasMany
    {
        return $this->hasMany(Round::class);
    }

    public function crmGroups(): HasMany
    {
        return $this->hasMany(CrmGroup::class);
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(CourseSession::class);
    }
}