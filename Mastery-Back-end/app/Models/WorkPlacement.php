<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkPlacement extends Model
{
    use HasUuids;

    protected $fillable = ['academic_node_id', 'work_type', 'assessment_id', 'assignment_id', 'created_by', 'status', 'reviewed_by', 'reviewed_at', 'rejection_reason'];

    protected $casts = ['reviewed_at' => 'datetime'];

    public function academicNode(): BelongsTo
    {
        return $this->belongsTo(AcademicNode::class);
    }

    public function assessment(): BelongsTo
    {
        return $this->belongsTo(Assessment::class);
    }

    public function assignment(): BelongsTo
    {
        return $this->belongsTo(Assignment::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
