<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ForecastSetting extends Model
{
    public const DEFAULTS = [
        'rain_cap_pct' => 40,
        'wet_hours' => 6,
        'min_wet_samples' => 3,
        'calibration_pct' => 0,
        'tolerance_pct' => 10,
    ];

    protected $fillable = ['id', 'values'];

    protected $casts = ['values' => 'array'];

    public static function policy(): array
    {
        return array_replace(self::DEFAULTS, self::find(1)?->values ?? []);
    }

    public static function rules(): array
    {
        return [
            'rain_cap_pct' => ['required', 'integer', 'between:0,40'],
            'wet_hours' => ['required', 'integer', 'between:3,6'],
            'min_wet_samples' => ['required', 'integer', 'between:3,20'],
            'calibration_pct' => ['required', 'integer', 'between:-15,15'],
            'tolerance_pct' => ['required', 'integer', 'between:5,30'],
        ];
    }
}
