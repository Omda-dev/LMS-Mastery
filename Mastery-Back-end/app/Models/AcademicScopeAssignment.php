<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AcademicScopeAssignment extends Model
{
    use HasUuids;

    protected $fillable = ['user_id', 'diploma_node_id', 'group_id'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function diplomaNode(): BelongsTo
    {
        return $this->belongsTo(AcademicNode::class, 'diploma_node_id');
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }
}
