<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AssessmentAudience extends Model
{
    use \Illuminate\Database\Eloquent\Concerns\HasUuids;

    public const TYPE_CRM_GROUP = 'crm_group';

    public const TYPE_MASTERY_GROUP = 'mastery_group';

    public const TYPE_STUDENT = 'student';

    protected $fillable = [
        'assessment_id',
        'crm_group_id',
        'mastery_group_id',
        'student_id',
        'audience_type',
    ];

    public function assessment(): BelongsTo
    {
        return $this->belongsTo(Assessment::class);
    }

    public function crmGroup(): BelongsTo
    {
        return $this->belongsTo(CrmGroup::class);
    }

    public function masteryGroup(): BelongsTo
    {
        return $this->belongsTo(MasteryGroup::class);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }
}