<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class HeatmapSalesPace
{
    public const HOUR = 19;

    private const MIN_DAYS = 4;

    private const MAX_DAYS = 8;

    private const WEIGHT = 0.25;

    /** Keep this separate from the morning forecast, prep calculations, and saved snapshots. */
    public function latest(CarbonImmutable $now): ?array
    {
        $now = $now->setTimezone(StoreWeather::TIMEZONE);
        $today = $now->startOfDay();
        $day = $today;
        if ($now->hour < self::HOUR) {
            $day = $day->subDay();
        }
        $runs = DB::table('production_forecast_snapshots')
            ->where('run_type', 'live')
            ->whereColumn('forecast_as_of', 'service_date')
            ->whereBetween('service_date', [$today->subDays(7)->toDateString(), $day->toDateString()])
            ->where('estimated_net_sales', '>', 0)
            ->orderByDesc('service_date')
            ->get(['service_date', 'captured_at', 'estimated_net_sales']);
        foreach ($runs as $run) {
            $date = CarbonImmutable::parse($run->service_date, StoreWeather::TIMEZONE)->startOfDay();
            $captured = CarbonImmutable::parse($run->captured_at, StoreWeather::TIMEZONE);
            if (! $captured->isSameDay($date) || $captured->hour >= 15 || $date->dayOfWeekIso < 5) {
                continue;
            }
            $point = $this->estimate($date, (float) $run->estimated_net_sales);
            if ($point !== null) {
                return $point;
            }
        }

        return null;
    }

    private function estimate(CarbonImmutable $date, float $morning): ?array
    {
        $target = $date->toDateString();
        $cutoff = $date->setTime(self::HOUR, 0);
        $history = [];
        $current = 0;
        $receipts = DB::table('financial_transactions')->where('type', 'payment')
            ->where('transacted_at', '>=', $date->subWeeks(16))
            ->where('transacted_at', '<', $cutoff)
            ->where('created_at', '<', $cutoff)
            ->orderBy('transacted_at')
            ->select(['amount', 'transacted_at', 'created_at'])->cursor();
        foreach ($receipts as $receipt) {
            $day = substr($receipt->transacted_at, 0, 10);
            $amount = (int) round((float) $receipt->amount * 100);
            if ($day === $target) {
                $current += $amount;

                continue;
            }
            if ($receipt->created_at >= $target.' 00:00:00') {
                // A receipt backdated later was not available when the pace check would have run.
                continue;
            }
            $history[$day] ??= ['total' => 0, 'early' => 0];
            $history[$day]['total'] += $amount;
            $earlyCutoff = sprintf('%s %02d:00:00', $day, self::HOUR);
            if ($receipt->transacted_at < $earlyCutoff && $receipt->created_at < $earlyCutoff) {
                $history[$day]['early'] += $amount;
            }
        }

        if ($current <= 0) {
            return null;
        }
        $ratios = [];
        foreach ($history as $day => $values) {
            if ($values['early'] > 0 && $values['early'] <= $values['total']
                && CarbonImmutable::parse($day, StoreWeather::TIMEZONE)->dayOfWeekIso === $date->dayOfWeekIso) {
                $ratios[] = $values['early'] / $values['total'];
            }
        }
        $ratios = array_slice($ratios, -self::MAX_DAYS);
        $count = count($ratios);
        if ($count < self::MIN_DAYS) {
            return null;
        }
        sort($ratios, SORT_NUMERIC);
        $middle = intdiv($count, 2);
        $share = $count % 2 ? $ratios[$middle] : ($ratios[$middle - 1] + $ratios[$middle]) / 2;
        $paid = $current / 100;
        $estimate = max($paid, (1 - self::WEIGHT) * $morning + self::WEIGHT * ($paid / $share));

        return [
            'service_date' => $target,
            'cutoff_hour' => self::HOUR,
            'morning_forecast' => $morning,
            'paid_at_cutoff' => $paid,
            'typical_share_pct' => round(100 * $share, 1),
            'sample_days' => $count,
            'closing_estimate' => round($estimate, 2),
        ];
    }
}
