<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'store_weather' => [
        'key' => env('VISUAL_CROSSING_API_KEY'),
        'coordinates' => env('STORE_WEATHER_COORDINATES', '14.185367,121.509690'),
        'location' => env('STORE_WEATHER_LOCATION', 'Luisiana, Laguna'),
        'opens_hour' => env('STORE_WEATHER_OPENS_HOUR', 15),
        'closes_hour' => env('STORE_WEATHER_CLOSES_HOUR', 22),
        // recency (default): the better of two trend forecasts by back-test, a recency-weighted level (v5, recent
        // service dates count more, half weight after 2-4 weeks, optionally leaving sold-out days out) or the flat
        // 12-day level (v4), used unless clearly worse than the weekday average.
        // level: recent sales level x weekday pattern, used when its back-test is at least as accurate as the
        // weekday average (it follows a rising or falling trend, so it over-forecasts less).
        // baseline: always the plain weekday average. auto: the tuned model when it clearly beats the average.
        'forecast_mode' => env('FORECAST_MODE', 'recency'),
    ],

    'forecast' => [
        // Feedback learning: the forecast corrects itself per factor (weekday, payday, holidays, rain) from its
        // own past misses, and only when that clearly beats the plain forecast on recent dates. See ForecastLearner.
        // Off by default: on this store's replay the corrections lowered accuracy on the dates they touched
        // (81.8% against 83.3% without). Set FORECAST_LEARNING=true to try it again once more sales build up.
        'learning' => (bool) env('FORECAST_LEARNING', false),
        // Accuracy the learner retries toward (0.9 = 90%): it tries more capable setups until it gets there or runs out
        'target_accuracy' => (float) env('FORECAST_TARGET_ACCURACY', 0.9),
        // 13th-month / Christmas bonus season: Dec pay-and-bonus weeks sell above the year's trend. With no
        // December history the forecast has nothing to learn from, so it applies this starting uplift to dates in
        // the window below; once there are 3+ past December dates it learns the real uplift instead. Set the
        // uplift to 1.0 to turn the factor off. Window is MM-DD, inclusive, within December.
        'thirteenth_month' => [
            'uplift' => (float) env('FORECAST_THIRTEENTH_MONTH_UPLIFT', 1.2),
            'start' => env('FORECAST_THIRTEENTH_MONTH_START', '12-13'),
            'end' => env('FORECAST_THIRTEENTH_MONTH_END', '12-31'),
        ],
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
