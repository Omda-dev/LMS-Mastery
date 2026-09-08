<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AssessmentDeliveryScope extends Model
{
    use HasUuids;

    protected $fillable = ['assessment_id', 'audience_key'];

    public function assessment(): BelongsTo
    {
        return $this->belongsTo(Assessment::class);
    }

    public function forms(): HasMany
    {
        return $this->hasMany(AssessmentForm::class, 'delivery_scope_id');
    }
}
