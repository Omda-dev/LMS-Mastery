<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AcademicNode extends Model
{
    use HasUuids;

    protected $fillable = ['parent_id', 'level', 'title', 'status', 'deletion_requested_at', 'deletion_requested_by'];

    protected $casts = ['deletion_requested_at' => 'datetime'];

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('created_at')->orderBy('id');
    }

    public function deletionRequester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deletion_requested_by');
    }

    public function placements(): HasMany
    {
        return $this->hasMany(WorkPlacement::class);
    }

    public function groups(): HasMany
    {
        return $this->hasMany(Group::class);
    }

    public function courses(): HasMany
    {
        return $this->hasMany(Course::class);
    }

    public function taxonomyTopics(): HasMany
    {
        return $this->hasMany(Topic::class, 'diploma_node_id')
            ->orderBy('display_order')
            ->orderBy('name');
    }

    public function sessionTopics(): BelongsToMany
    {
        return $this->belongsToMany(
            Topic::class,
            'session_topic',
            'session_id',
            'topic_id',
        )
            ->withPivot(['weight_percentage', 'display_order'])
            ->withTimestamps()
            ->orderByPivot('display_order');
    }
}
