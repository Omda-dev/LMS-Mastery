<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AiModule extends Model
{
    protected $table = 'modules';

    protected $primaryKey = 'module_id';

    protected $keyType = 'int';

    public $incrementing = false;

    public const CREATED_AT = null;

    protected $fillable = [
        'diploma_id',
        'module_id',
        'module_name',
    ];

    protected function casts(): array
    {
        return [
            'module_id' => 'integer',
            'updated_at' => 'datetime',
        ];
    }
}