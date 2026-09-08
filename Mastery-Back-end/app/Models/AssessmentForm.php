<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AssessmentForm extends Model
{
    use \Illuminate\Database\Eloquent\Concerns\HasUuids;

    protected $fillable = [
        'assessment_id',
        'form_index',
        'version',
        'deterministic_seed',
        'delivery_scope_id',
        'seed',
        'status',
    ];

    public function assessment(): BelongsTo
    {
        return $this->belongsTo(Assessment::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(FormItem::class, 'form_id');
    }

    public function formQuestions(): HasMany
    {
        return $this->hasMany(AssessmentFormQuestion::class, 'form_id');
    }

    public function deliveryScope(): BelongsTo
    {
        return $this->belongsTo(AssessmentDeliveryScope::class, 'delivery_scope_id');
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(Attempt::class, 'form_id');
    }

    public function isDeliverable(): bool
    {
        if ($this->relationLoaded('formQuestions') && $this->formQuestions->isNotEmpty()) {
            return true;
        }

        if ($this->relationLoaded('items') && $this->items->isNotEmpty()) {
            return true;
        }

        return $this->formQuestions()->exists() || $this->items()->exists();
    }
}