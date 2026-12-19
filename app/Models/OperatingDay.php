<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OperatingDay extends Model
{
    protected $primaryKey = 'date';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['date', 'is_open', 'note', 'updated_by'];

    protected $casts = ['is_open' => 'boolean'];
}
