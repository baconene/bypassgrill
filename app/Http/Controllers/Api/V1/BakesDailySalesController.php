<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\OperatingInsights;
use App\Services\StoreWeather;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class BakesDailySalesController
{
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

        $zone = StoreWeather::TIMEZONE;
        $today = CarbonImmutable::today($zone);
        $validator = Validator::make($request->query(), [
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
            ], 422, ['Cache-Control' => 'private, no-store']);
        }

        $data = $validator->validated();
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
        ], 200, ['Cache-Control' => 'private, no-store']);
    }
}
