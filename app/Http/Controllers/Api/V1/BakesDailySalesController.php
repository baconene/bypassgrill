<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\OperatingInsights;
use App\Services\StoreWeather;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;

class BakesDailySalesController
{
    private const SHARE_HEADERS = [
        'Cache-Control' => 'private, no-store',
        'Referrer-Policy' => 'no-referrer',
        'X-Robots-Tag' => 'noindex, nofollow',
    ];

    public function __invoke(Request $request, OperatingInsights $insights): JsonResponse
    {
        $token = $request->bearerToken();
        $digest = config('bakes.daily_sales_token_sha256');

        if (! is_string($digest) || ! preg_match('/\A[a-f0-9]{64}\z/', $digest)
            || ! is_string($token) || ! preg_match('/\A[a-f0-9]{64}\z/', $token)
            || ! hash_equals($digest, hash('sha256', $token))) {
            return response()->json(['message' => 'Unauthenticated.'], 401, [
                'WWW-Authenticate' => 'Bearer',
                'Cache-Control' => 'private, no-store',
            ]);
        }

        return $this->dailySales($request->query(), $insights);
    }

    public function createShare(Request $request): JsonResponse
    {
        $data = $this->dateRange($request->only('from', 'to'));
        if ($data instanceof JsonResponse) {
            return $data;
        }

        $origin = rtrim((string) config('app.url'), '/');
        if (! app()->environment(['local', 'testing']) && parse_url($origin, PHP_URL_SCHEME) !== 'https') {
            return response()->json(['message' => 'A secure share URL is unavailable.'], 503, self::SHARE_HEADERS);
        }

        $expires = now()->addHour();
        $path = URL::temporarySignedRoute('api.bakes.shared-daily-sales', $expires, $data, absolute: false);

        return response()->json([
            'url' => $origin.$path,
            'expires_at' => $expires->toIso8601String(),
        ], 201, self::SHARE_HEADERS);
    }

    public function shared(Request $request, OperatingInsights $insights): JsonResponse
    {
        if (! URL::hasValidSignature($request, absolute: false) || ! $request->query('expires')) {
            return response()->json(['message' => 'Not found.'], 404, self::SHARE_HEADERS);
        }

        return $this->dailySales($request->query(), $insights, self::SHARE_HEADERS);
    }

    private function dateRange(array $input, array $headers = ['Cache-Control' => 'private, no-store']): array|JsonResponse
    {
        $zone = StoreWeather::TIMEZONE;
        $today = CarbonImmutable::today($zone);
        $validator = Validator::make($input, [
            'from' => ['bail', 'required', 'date_format:Y-m-d'],
            'to' => ['bail', 'required', 'date_format:Y-m-d', 'after_or_equal:from', 'before:'.$today->toDateString()],
        ]);

        $validator->after(function ($validator) use ($zone) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $from = CarbonImmutable::parse($validator->getData()['from'], $zone);
            $to = CarbonImmutable::parse($validator->getData()['to'], $zone);

            if ($to->greaterThan($from->addDays(365))) {
                $validator->errors()->add('to', 'The range may span at most 366 inclusive dates.');
            }
        });

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Invalid date range.',
                'errors' => $validator->errors(),
            ], 422, $headers);
        }

        return $validator->validated();
    }

    private function dailySales(
        array $input,
        OperatingInsights $insights,
        array $headers = ['Cache-Control' => 'private, no-store'],
    ): JsonResponse {
        $data = $this->dateRange($input, $headers);
        if ($data instanceof JsonResponse) {
            return $data;
        }

        $zone = StoreWeather::TIMEZONE;
        $from = CarbonImmutable::parse($data['from'], $zone)->startOfDay();
        $to = CarbonImmutable::parse($data['to'], $zone)->startOfDay();
        $sales = $insights->dailyNetSales($from, $to->addDay());
        ksort($sales);
        $days = [];

        foreach ($sales as $date => $day) {
            $days[] = [
                'date' => $date,
                'net_sales_centavos' => (int) round($day['net'] * 100),
                'positive_payments' => $day['receipts'],
            ];
        }

        return response()->json([
            'from' => $data['from'],
            'to' => $data['to'],
            'currency' => 'PHP',
            'timezone' => $zone,
            'days' => $days,
        ], 200, $headers);
    }
}
