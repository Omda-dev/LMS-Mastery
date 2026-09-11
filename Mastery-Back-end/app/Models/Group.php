<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Group extends Model
{
    use HasUuids;

    protected $fillable = [
        'name',
        'external_id',
        'academic_node_id',
        'start_date',
        'end_date',
        'status',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
    ];

    public function academicNode(): BelongsTo
    {
        return $this->belongsTo(AcademicNode::class, 'academic_node_id');
    }

    public function diploma(): BelongsTo
    {
        return $this->academicNode();
    }

    public function enrollments(): HasMany
    {
        return $this->hasMany(Enrollment::class);
    }

    public function students(): BelongsToMany
    {
        return $this->belongsToMany(
            Student::class,
            'enrollments'
        )->withPivot([
            'id',
            'status',
            'enrolled_at',
            'completed_at',
        ])->withTimestamps();
    }

    public function assessments(): BelongsToMany
    {
        return $this->belongsToMany(
            Assessment::class,
            'assessment_group'
        );
    }

    public function groupSessions(): HasMany
    {
        return $this->hasMany(GroupSession::class);
    }

    public function studentSessionProgresses(): HasMany
    {
        return $this->hasMany(StudentSessionProgress::class);
    }
}
