<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class ForecastReplayComparison
{
    public function compare(array $draft): array
    {
        $today = CarbonImmutable::now(StoreWeather::TIMEZONE)->startOfDay();
        $saved = DB::table('production_forecast_snapshots as s')->where('s.service_date', '<', $today->toDateString())
            ->whereNotNull('s.estimated_net_sales')
            ->where(function ($query) {
                $query->where(function ($q) {
                    $q->where('s.run_type', 'live')->whereColumn('s.service_date', 's.forecast_as_of')
                        ->whereRaw('TIME(s.captured_at) < ?', ['15:00:00'])
                        ->whereRaw('DATE(s.captured_at) = s.service_date');
                })->orWhere(function ($q) {
                    $q->where('s.run_type', 'replay')->whereIn('s.result', ['hit', 'miss'])
                        ->whereNotNull('s.actual_net_sales')
                        ->whereNotExists(fn ($next) => $next->selectRaw('1')->from('production_forecast_snapshots as n')
                            ->whereColumn('n.run_type', 's.run_type')->whereColumn('n.service_date', 's.service_date')
                            ->where('n.result', '!=', 'pending')->whereColumn('n.forecast_as_of', '>', 's.forecast_as_of'));
                });
            })->orderBy('s.service_date')->get();
        $live = $saved->where('run_type', 'live');
        $actual = $live->isEmpty() ? collect() : DB::table('financial_transactions')->where('type', 'payment')
            ->where('transacted_at', '>=', $live->first()->service_date)
            ->where('transacted_at', '<', $today)
            ->selectRaw('DATE(transacted_at) AS day, SUM(amount) AS net')
            ->groupByRaw('DATE(transacted_at)')->havingRaw('SUM(CASE WHEN amount > 0 THEN 1 ELSE 0 END) > 0')
            ->pluck('net', 'day');
        $live = $live->filter(fn ($row) => $actual->has($row->service_date))->map(function ($row) use ($actual) {
            $row->actual_net_sales = $actual[$row->service_date];

            return $row;
        })->values()->all();
        $history = $saved->where('run_type', 'replay')->values()->all();
        // Compare an early tuning period with a later, untouched result. December's long-lead rows are
        // a separate check, not silently merged into the November one-day holdout.
        $train = array_filter($history, fn ($row) => $row->service_date < '2026-11-01');
        $holdout = array_filter($history, fn ($row) => $row->service_date >= '2026-11-01' && $row->service_date < '2026-12-01');
        $december = array_filter($history, fn ($row) => $row->service_date >= '2026-12-01');
        $liveCut = $live ? CarbonImmutable::parse($live[0]->service_date)->addWeek()->toDateString() : '';
        $liveTrain = array_filter($live, fn ($row) => $row->service_date < $liveCut);
        $liveHoldout = array_filter($live, fn ($row) => $row->service_date >= $liveCut);
        $caps = [];
        foreach ([40, 15, 10, 5, 0] as $cap) {
            $settings = ['rain_cap_pct' => $cap, 'calibration_pct' => 0] + $draft;
            $caps[] = ['cap' => $cap, 'early' => $this->score($liveTrain, $settings), 'later' => $this->score($liveHoldout, $settings)];
        }

        return [
            'groups' => [
                'replay_train' => $this->compareGroup($train, $draft),
                'replay_holdout' => $this->compareGroup($holdout, $draft),
                'replay_december' => $this->compareGroup($december, $draft),
                'live_early' => $this->compareGroup($liveTrain, $draft),
                'live_later' => $this->compareGroup($liveHoldout, $draft),
            ],
            'rain_caps' => $caps,
            'affected_live_dates' => count(array_filter($live, fn ($row) => ($row->raw_rain_factor ?? $row->rain_factor ?? 1) < 1)),
        ];
    }

    private function compareGroup(array $rows, array $draft): array
    {
        return [
            'from' => $rows ? reset($rows)->service_date : null,
            'to' => $rows ? end($rows)->service_date : null,
            'saved' => $this->score($rows, null, (int) $draft['tolerance_pct']),
            'candidate' => $this->score($rows, $draft),
        ];
    }

    private function score(array $rows, ?array $config, int $tolerance = 10): array
    {
        $absolute = $signed = $hits = 0;
        foreach ($rows as $row) {
            $estimate = (float) $row->estimated_net_sales;
            if ($config !== null) {
                $applied = (float) ($row->rain_factor ?? 1);
                $uncapped = (float) ($row->raw_rain_factor ?? $applied);
                // Reprice only the saved separate rain rule, never target-day observed rain.
                // A historically ineligible rain event cannot be reconstructed from saved rows.
                $unscaled = $estimate / (1 + (float) ($row->calibration_pct ?? 0) / 100);
                $candidate = max($uncapped, 1 - (float) $config['rain_cap_pct'] / 100);
                if (($row->forecast_rainy_hours ?? 0) < (int) $config['wet_hours']) {
                    $candidate = 1;
                }
                $estimate = round(round($unscaled / $applied * $candidate, 2) * (1 + (float) $config['calibration_pct'] / 100), 2);
                $tolerance = (int) $config['tolerance_pct'];
            }
            $gap = round((float) $row->actual_net_sales - $estimate, 2);
            $absolute += abs($gap);
            $signed += $gap;
            $hits += (int) (abs($gap) <= round(abs($estimate) * $tolerance / 100, 2));
        }
        $n = count($rows);

        return ['n' => $n, 'mae' => $n ? round($absolute / $n, 2) : null, 'bias' => $n ? round($signed / $n, 2) : null, 'hits' => $hits];
    }
}
