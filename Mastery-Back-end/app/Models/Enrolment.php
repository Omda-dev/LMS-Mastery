<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Enrolment extends Model
{
    use \Illuminate\Database\Eloquent\Concerns\HasUuids;

    protected $fillable = [
        'student_id',
        'crm_group_id',
        'round_id',
        'crm_external_id',
        'status',
        'enrolled_at',
        'withdrawn_at',
        'last_synced_at',
    ];

    protected function casts(): array
    {
        return [
            'enrolled_at' => 'datetime',
            'withdrawn_at' => 'datetime',
            'last_synced_at' => 'datetime',
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function crmGroup(): BelongsTo
    {
        return $this->belongsTo(CrmGroup::class);
    }

    public function round(): BelongsTo
    {
        return $this->belongsTo(Round::class);
    }

    public function instructorScopes(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(InstructorScope::class, 'crm_group_id', 'crm_group_id');
    }
}