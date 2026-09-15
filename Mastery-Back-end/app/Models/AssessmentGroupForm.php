<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One assessment's Group -> Form assignment ("Full Stack Group 1" -> "Form
 * A"). See the migration for the two unique constraints that make this
 * strictly one-to-one within an assessment (one form per group, one group
 * per form) — never enforced here in PHP, always at the database level.
 */
class AssessmentGroupForm extends Model
{
    use HasUuids;

    protected $fillable = [
        'assessment_id',
        'group_id',
        'assessment_form_id',
    ];

    public function assessment(): BelongsTo
    {
        return $this->belongsTo(Assessment::class);
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    public function form(): BelongsTo
    {
        return $this->belongsTo(AssessmentForm::class, 'assessment_form_id');
    }
}
