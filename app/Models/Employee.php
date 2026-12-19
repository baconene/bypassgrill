<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Employee extends Model
{
    protected $fillable = [
        'user_id', 'name', 'position', 'employment_type', 'salary_type',
        'base_rate', 'is_active', 'hired_at', 'notes',
    ];

    protected $casts = [
        'base_rate' => 'decimal:2',
        'is_active' => 'boolean',
        'hired_at'  => 'date',
    ];

    /** The login this employee record belongs to, if linked */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function payrollRecords(): HasMany
    {
        return $this->hasMany(PayrollRecord::class);
    }
}
