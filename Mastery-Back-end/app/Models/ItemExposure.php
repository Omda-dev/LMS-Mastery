<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class ItemExposure extends Model
{
    use HasUuids;

    protected $fillable = ['delivery_scope_id', 'question_id', 'form_id', 'exposed_at'];

    protected $casts = ['exposed_at' => 'datetime'];
}
