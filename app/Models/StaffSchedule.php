<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StaffSchedule extends Model
{
    public const TYPES = ['leave', 'out', 'shift'];

    public const APPROVAL_STATUSES = ['pending', 'approved', 'rejected'];

    protected $attributes = ['approval_status' => 'pending', 'approval_version' => 1];

    protected $fillable = ['user_id', 'type', 'start_date', 'end_date', 'start_time', 'end_time', 'note', 'created_by'];

    protected $casts = ['start_date' => 'date', 'end_date' => 'date', 'approval_version' => 'integer', 'reviewed_at' => 'datetime'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
