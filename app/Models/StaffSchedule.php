<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StaffSchedule extends Model
{
    public const TYPES = ['leave', 'out', 'shift'];

    protected $fillable = ['user_id', 'type', 'start_date', 'end_date', 'start_time', 'end_time', 'note', 'created_by'];

    protected $casts = ['start_date' => 'date', 'end_date' => 'date'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
