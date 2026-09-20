<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LearningMaterial extends Model
{
    use HasFactory;

    protected $fillable = [
        'uploaded_by',
        'reviewed_by',
        'reviewed_at',
        'name',
        'original_name',
        'disk',
        'path',
        'mime_type',
        'size_bytes',
        'diploma_node_id',
        'session_node_id',
        'topic_id',
        'group_id',
        'diploma',
        'session',
        'status',
        'processing_error',
        'deletion_requested_at',
        'deletion_requested_by',
    ];

    protected $casts = [
        'size_bytes' => 'integer',
        'deletion_requested_at' => 'datetime',
        'reviewed_at' => 'datetime',
    ];

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function deletionRequester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deletion_requested_by');
    }

    public function diplomaNode(): BelongsTo
    {
        return $this->belongsTo(AcademicNode::class, 'diploma_node_id');
    }

    public function sessionNode(): BelongsTo
    {
        return $this->belongsTo(AcademicNode::class, 'session_node_id');
    }

    public function topic(): BelongsTo
    {
        return $this->belongsTo(Topic::class);
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }
}
