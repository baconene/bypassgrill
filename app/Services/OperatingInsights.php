<?php

namespace App\Services;

use App\Models\ForecastSetting;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class OperatingInsights
{
    /** @var array<string, array> Tuning results keyed by the training data they were computed from */
    private array $tuned = [];

    public function __construct(
        private StoreWeather $weather,
        private ProductionDemandModel $model,
        private HolidayCalendar $calendar,
        private StockSignals $stock,
        private HrisStaffing $staffing,
        private ServiceDayNotes $notes,
        private ForecastLearner $learner,
    ) {}

    public function forecast(CarbonImmutable $now): array
    {
        $policy = ForecastSetting::policy();
        $today = $now->startOfDay();
        $serviceDates = $this->forecastDates($now);
        $sales = $this->sales($today);
        $items = DB::table('order_items as i')->join('orders as o', 'i.order_id', '=', 'o.id')
            ->join('products as p', 'i.product_id', '=', 'p.id')
            ->where('o.created_at', '<', $today)
            ->where('o.payment_status', 'paid')->where('o.status', '!=', 'cancelled')
            ->where('i.status', '!=', 'cancelled')->where('p.is_active', true)
            ->selectRaw('DATE(o.created_at) as day, p.id, p.name, SUM(i.quantity) as units')
            ->groupByRaw('DATE(o.created_at), p.id, p.name')->get()->groupBy('day');
        $orders = DB::table('orders')->where('created_at', '<', $today)
            ->where('payment_status', 'paid')->where('status', '!=', 'cancelled')
            ->selectRaw('DATE(created_at) as day, COUNT(*) as orders')->groupByRaw('DATE(created_at)')
            ->pluck('orders', 'day')->all();
        $salesHistory = $this->productionSales($sales);
        $forecast = $this->weather->serviceWeather($serviceDates, $now, forecast: true);
        $weatherHistory = $this->weather->trainingWeather(array_reverse(array_keys($salesHistory)), $now);
        $soldOut = $salesHistory === [] ? [] : $this->stock->soldOutDays($this->date(array_key_first($salesHistory)), $today);
        $training = $this->usual($this->training($salesHistory, $weatherHistory, $soldOut));
        [$validation, $fit] = $this->tune($training, $policy);
        $economics = $this->stock->economics($today);
        $unitHistory = $items->map(fn ($rows) => (int) $rows->sum('units'))->all();

        $result = $month = [];
        foreach ($serviceDates as $date) {
            $target = $this->date($date);
            $payday = $this->payday($target);
            $weather = $forecast[$date];
            $nearPayday = WeekdaySalesRank::nearPayday($target);
            $weekday = array_filter($training, fn ($day) => $day['weekday'] === $target->dayOfWeekIso);
            $weekdaySales = array_column($weekday, 'net_sales', 'date');
            $rank = WeekdaySalesRank::summarize($weekdaySales, $date);
            $weights = $this->model->weights($weekday, ['near_payday' => $nearPayday, 'rainy' => $weather['rainy']], $validation['use_context']);
            $baseline = array_fill_keys(array_keys($weekday), 1);
            $point = $this->estimateDay($target, $weekday, $weather, $fit, $weights, $baseline, $training, $policy);
            $month[] = $point;
            $salesEstimate = $point['net_sales'];

            if (count($month) > 3) {
                continue;
            }

            // Prep follows the sales forecast: a special-day uplift, or the recent trend against the weekday average
            $scale = ($point['uplift'] ?? 1.0) * ($point['trend'] ?? 1.0) * ($point['rain_factor'] ?? 1.0) * ($point['learned_factor'] ?? 1.0) * (1 + $policy['calibration_pct'] / 100);
            // A sold-out day recorded what stock allowed, so read it as at least a busy day for that product
            $soldOutUnits = fn (int $productId, array $daily) => $this->uncapSoldOut($productId, $daily, $soldOut);
            $stockWeights = array_intersect_key($weights, $unitHistory);
            $baselineUnits = $this->model->estimate($unitHistory, array_intersect_key($baseline, $unitHistory));
            $units = count($stockWeights) >= 2 ? round($this->model->estimate($unitHistory, $stockWeights) * $scale, 2) : null;
            $ordered = array_intersect_key($orders, $weights);
            $projectedOrders = count($ordered) >= 2 ? $this->model->estimate($ordered, $weights) : null;
            $baselineOrders = count($ordered) >= 2 ? $this->model->estimate($ordered, $baseline) : null;
            $products = [];
            if ($units !== null) {
                $lines = collect(array_keys($stockWeights))->flatMap(fn ($d) => $items[$d]->map(fn ($item) => [$d, $item]))->groupBy(fn ($line) => $line[1]->id);
                foreach ($lines as $group) {
                    $byDay = $group->mapWithKeys(fn ($line) => [$line[0] => (int) $line[1]->units])->all();
                    $firstSale = min(array_keys($byDay));
                    $productWeights = array_filter($stockWeights, fn ($d) => $d >= $firstSale, ARRAY_FILTER_USE_KEY);
                    $daily = $soldOutUnits((int) $group->first()[1]->id, array_replace(array_fill_keys(array_keys($productWeights), 0), $byDay));
                    $suggested = (int) ceil($this->model->estimate($daily, $productWeights) * $scale);
                    if ($suggested > 0) {
                        sort($daily);
                        $products[] = [
                            'id' => (int) $group->first()[1]->id,
                            'name' => $group->first()[1]->name,
                            'suggested' => $suggested,
                            'busy' => max($suggested, (int) ceil($daily[(int) ceil(count($daily) * 0.75) - 1])),
                            'sold_out_days' => count(array_filter(array_keys($byDay), fn ($d) => in_array((int) $group->first()[1]->id, $soldOut[$d] ?? [], true))),
                        ];
                    }
                }
                usort($products, fn ($a, $b) => $b['suggested'] <=> $a['suggested'] ?: strcmp($a['name'], $b['name']));
            }

            $result[] = [
                'date' => $date, 'payday' => $payday, 'rain_chance' => $weather['rain_chance'],
                'sample_days' => count($weekday), 'units' => $units,
                'weekday_units' => $baselineUnits,
                'weekday_rank' => $rank,
                'payday_distance' => WeekdaySalesRank::paydayDistance($target),
                'near_payday' => $nearPayday,
                'orders' => $projectedOrders,
                'typical_orders' => $baselineOrders,
                'net_sales' => $salesEstimate,
                'range_low' => $point['range_low'],
                'range_high' => $point['range_high'],
                'special_day' => $point['special_day'],
                'holiday' => $point['holiday'],
                'uplift' => $point['uplift'],
                'forecast_rainy_hours' => $point['forecast_rainy_hours'],
                'rain_factor' => $point['rain_factor'],
                'learned_factor' => $point['learned_factor'],
                'learned_from' => $point['learned_from'],
                'money' => StockSignals::dayMoney($salesEstimate, $economics),
                'net_sales_samples' => array_values($weekday),
                'products' => $products,
            ];
        }

        $cover = $this->stock->stockCover($result);
        foreach ($result as &$day) {
            $day['stock'] = $cover[$day['date']] ?? ['short' => [], 'cost_to_cover' => 0.0, 'limited' => []];
        }
        unset($day);

        return ['days' => $result, 'month' => $month, 'economics' => $economics, 'model' => $validation + [
            'uplifts' => $fit['uplifts'],
            'settings' => $validation['mode'] === 'factors' ? ProductionDemandModel::describe($validation['config']) : null,
            'training_days' => count($training),
            'weather_days' => count(array_filter($training, fn ($day) => $day['rainy'] !== null)),
        ]];
    }

    public function replayData(CarbonImmutable $from, CarbonImmutable $now): array
    {
        $sales = $this->sales($now->startOfDay(), $from);
        $history = $this->productionSales($sales);
        $weather = $this->weather->trainingWeather(array_reverse(array_keys($history)), $now);
        $soldOut = $this->stock->soldOutDays($from, $now->startOfDay());

        $transactionDay = 'DATE(transacted_at)';
        $recordedDay = 'DATE(created_at)';
        $availableDay = "CASE WHEN $recordedDay > $transactionDay THEN $recordedDay ELSE $transactionDay END";
        $ledger = DB::table('financial_transactions')->where('type', 'payment')
            ->where('transacted_at', '>=', $from)->where('transacted_at', '<', $now->startOfDay())
            ->selectRaw("$transactionDay as day, $availableDay as available_day, SUM(amount) as net,
                SUM(CASE WHEN amount > 0 THEN 1 ELSE 0 END) as receipts")
            ->groupByRaw("$transactionDay, $availableDay")->orderBy('available_day')->get()->all();

        return ['training' => $this->training($history, $weather, $soldOut), 'sales' => $sales, 'ledger' => $ledger];
    }

    public function replayForecast(CarbonImmutable $asOf, array $history, ?array $policy = null): array
    {
        $policy ??= ForecastSetting::policy();
        $training = $this->usual(array_filter($history, fn ($row) => $row['date'] < $asOf->toDateString()));
        [$validation, $fit] = $this->tune($training, $policy);
        $month = [];
        foreach ($this->forecastDates($asOf) as $date) {
            $target = $this->date($date);
            $weekday = array_filter($training, fn ($day) => $day['weekday'] === $target->dayOfWeekIso);
            // A replay uses past observations to form a climatology. The target's observed
            // weather is kept out of its prediction, and today's provider forecast is never queried.
            $weather = ['rainy' => null, 'rain_chance' => null, 'condition' => null];
            $weights = $this->model->weights($weekday,
                ['near_payday' => WeekdaySalesRank::nearPayday($target), 'rainy' => null], $validation['use_context']);
            $month[] = $this->estimateDay($target, $weekday, $weather, $fit,
                $weights, array_fill_keys(array_keys($weekday), 1), $training, $policy);
        }

        return ['month' => $month, 'model' => $validation];
    }

    /** Tunes once per distinct training set: replay dates between weekends share the same sales. */
    private function tune(array $training, ?array $policy = null): array
    {
        $policy ??= ForecastSetting::policy();
        $key = $policy['wet_hours'].':'.md5(json_encode(array_map(fn ($day) => [$day['net_sales'], $day['rainy'], $day['rainy_hours'] ?? null, $day['special'] ?? null, $day['sold_out'] ?? false], $training)));
        if (!isset($this->tuned[$key])) {
            $validation = $this->model->validate($training);
            // The tuner still runs so its back-test stays visible; it is used only when enabled
            $mode = config('services.store_weather.forecast_mode', 'recency');
            if ($mode === 'recency') {
                // The better of the recency-weighted (v5) and flat-window (v4) trend forecasts, kept unless its
                // back-test is clearly worse than the weekday average, so the method does not flip run to run
                $recency = $validation['recency_mae'];
                $level = $validation['level_mae'];
                $pick = match (true) {
                    $recency !== null && ($level === null || $recency <= $level) => 'recency',
                    $level !== null => 'level',
                    default => 'baseline',
                };
                $pickMae = ['recency' => $recency, 'level' => $level, 'baseline' => null][$pick];
                $wins = $pickMae !== null && $validation['weekday_mae'] !== null && $pickMae <= $validation['weekday_mae'] * 1.03;
                $validation = ['mode' => $wins ? $pick : 'baseline', 'use_context' => false] + $validation;
                if ($validation['mode'] === 'recency') {
                    $validation['ranges'] = $validation['recency_ranges'] ?: $validation['ranges'];
                }
            } elseif ($mode === 'level') {
                // Kept unless its back-test is clearly worse, so the forecast does not flip method run to run
                $levelWins = $validation['level_mae'] !== null && $validation['level_mae'] <= $validation['weekday_mae'] * 1.03;
                $validation = ['mode' => $levelWins ? 'level' : 'baseline', 'use_context' => false] + $validation;
            } elseif ($mode !== 'auto') {
                $validation = ['mode' => 'baseline', 'use_context' => false, 'forced_baseline' => true] + $validation;
            }
            // How rain-all-evening nights sell against the forecast; applied only with a live hourly forecast
            $validation['rain'] = $this->model->rainFactor($training, $validation['recency']['half_life'] ?? 21, $policy['wet_hours']);
            // December 13th-month / bonus-season uplift: learned once there is history, else the admin starting value
            $season = config('services.forecast.thirteenth_month');
            $validation['season'] = (float) ($season['uplift'] ?? 1.0) > 1.0
                ? $this->model->seasonalUplift($training, 'thirteenth_month', (float) $season['uplift'], $validation['recency']['half_life'] ?? 21)
                : ['factor' => 1.0, 'days' => 0, 'source' => 'off'];
            // Feedback correction learned from the forecast's own past misses, per factor (see ForecastLearner).
            // Sits on top of the simple methods only; the tuned 'factors'/'context' modes already weigh factors.
            $learning = (bool) config('services.forecast.learning', false);
            $validation['learner'] = $learning && in_array($validation['mode'], ['recency', 'level', 'baseline'], true)
                ? $this->learner->train($training, ['mode' => $validation['mode']] + ($validation['recency'] ?? []),
                    (float) config('services.forecast.target_accuracy', ForecastLearner::TARGET_ACCURACY))
                : ['active' => false, 'disabled' => !$learning, 'weights' => [], 'factors' => [],
                    'reason' => $learning ? 'Off for this forecast method.' : 'Turned off in settings (FORECAST_LEARNING).'];
            $kinds = $validation['config'] === null ? [] : ProductionDemandModel::kinds($validation['config']['kinds']);
            $this->tuned[$key] = [$validation, $validation + [
                'uplifts' => $kinds === [] ? [] : $this->model->uplifts($training, $kinds),
            ]];
        }

        return $this->tuned[$key];
    }

    private function forecastDates(CarbonImmutable $now): array
    {
        $today = $now->startOfDay();
        $serviceDates = [];
        $until = $today->addDays(30);
        for ($day = $today; $day->lt($until); $day = $day->addDay()) {
            if ($day->dayOfWeekIso >= 5 && $day->addHours((int) config('services.store_weather.opens_hour'))->gt($now)) {
                $serviceDates[] = $day->toDateString();
            }
        }

        return $serviceDates;
    }

    private function training(array $salesHistory, array $weatherHistory, array $soldOut = []): array
    {
        $training = [];
        foreach ($salesHistory as $date => $netSales) {
            $day = $this->date($date);
            $training[$date] = [
                'date' => $date, 'weekday' => $day->dayOfWeekIso, 'net_sales' => $netSales,
                'near_payday' => WeekdaySalesRank::nearPayday($day),
                'special' => $this->calendar->specialDay($day),
                'rainy' => $weatherHistory[$date]['rainy'],
                'condition' => $weatherHistory[$date]['condition'],
                'rain_mm' => $weatherHistory[$date]['rain_mm'],
                'rainy_hours' => $weatherHistory[$date]['rainy_hours'],
                'sold_out' => isset($soldOut[$date]),
                'unusual' => in_array($date, $this->unusualDates ??= $this->notes->unusualDates(), true),
            ];
        }

        return $training;
    }

    private function estimateDay(CarbonImmutable $target, array $weekday, array $weather, array $fit, array $weights, array $baseline, array $training, array $policy): array
    {
        $useContext = $fit['mode'] === 'context';
        $weekdaySales = array_column($weekday, 'net_sales', 'date');
        $nearPayday = WeekdaySalesRank::nearPayday($target);
        $hasLiveWeather = $weather['rainy'] !== null;
        $historicalRain = $hasLiveWeather ? null : $this->historicalRainChance($weekday, $target);
        $special = $this->calendar->specialDay($target);
        $uplift = null;
        $salesEstimate = count($weekday) >= 2
            ? $this->model->estimate($weekdaySales, in_array($fit['mode'], ['baseline', 'level', 'recency'], true) ? $baseline : $weights)
            : null;
        if ($salesEstimate !== null && $fit['mode'] === 'factors') {
            $config = $fit['config'];
            $factor = fn (?bool $rainy) => $this->model->factorEstimate($weekday, $target->toDateString(), $special, $fit['uplifts'], $rainy, $config);
            $chance = $historicalRain === null ? null : $historicalRain / 100;
            $point = $factor($hasLiveWeather ? $weather['rainy'] : null);
            $tuned = $chance === null ? $point['estimate']
                : $chance * $factor(true)['estimate'] + (1 - $chance) * $factor(false)['estimate'];
            $weekdayAverage = $this->model->estimate($weekdaySales, $baseline);
            $salesEstimate = round($config['blend'] * $tuned * $fit['bias'] + (1 - $config['blend']) * $weekdayAverage, 2);
            // The uplift actually applied after blending with the weekday average
            $uplift = $special === null || $point['uplift'] == 1.0 ? null : round(1 + $config['blend'] * ($point['uplift'] - 1), 3);
        } elseif ($salesEstimate !== null && $historicalRain !== null && $useContext) {
            $rainyWeights = $this->model->weights($weekday, ['near_payday' => $nearPayday, 'rainy' => true], true);
            $dryWeights = $this->model->weights($weekday, ['near_payday' => $nearPayday, 'rainy' => false], true);
            $chance = $historicalRain / 100;
            $salesEstimate = round($chance * $this->model->estimate($weekdaySales, $rainyWeights)
                + (1 - $chance) * $this->model->estimate($weekdaySales, $dryWeights), 2);
        }

        $trend = null;
        if ($salesEstimate !== null && $fit['mode'] === 'level') {
            $weekdayAverage = $this->model->estimate($weekdaySales, $baseline);
            $level = $this->model->levelEstimate($training, $target->dayOfWeekIso);
            if ($level !== null) {
                $salesEstimate = $level;
                $trend = $weekdayAverage > 0 ? round($level / $weekdayAverage, 3) : null;
            }
        }
        if ($salesEstimate !== null && $fit['mode'] === 'recency' && $fit['recency'] !== null) {
            $weekdayAverage = $this->model->estimate($weekdaySales, $baseline);
            $recent = $this->model->recencyEstimate($training, $target->dayOfWeekIso, $target->toDateString(),
                $fit['recency']['half_life'], $fit['recency']['skip_sold_out']);
            if ($recent !== null) {
                $salesEstimate = $recent;
                $trend = $weekdayAverage > 0 ? round($recent / $weekdayAverage, 3) : null;
            }
        }
        // The December bonus season lifts sales above the year's trend; applied whether or not there is history yet
        if ($salesEstimate !== null && $special === 'thirteenth_month' && ($fit['season']['factor'] ?? 1.0) != 1.0) {
            $uplift = $fit['season']['factor'];
            $salesEstimate = round($salesEstimate * $uplift, 2);
        }
        // Rain expected through the service hours: lower the estimate by what such nights have sold, once there
        // are enough of them. Only with a live hourly forecast; replays never see the weather ahead of time.
        $forecastRainyHours = $hasLiveWeather ? ($weather['rainy_hours'] ?? null) : null;
        // The learned correction for this date's factors. When it has learned rain itself, the separate rain
        // factor below is skipped so rain is not counted twice.
        $learner = $fit['learner'] ?? ['active' => false];
        $features = ForecastLearner::features($target->dayOfWeekIso, $nearPayday, $special, $forecastRainyHours, $learner['feature_set'] ?? 'basic');
        $learnedFactor = null;
        if ($salesEstimate !== null && !empty($learner['active'])) {
            $learnedFactor = $this->learner->correction($learner, $features);
            $salesEstimate = round($salesEstimate * $learnedFactor, 2);
        }
        $learnerHasRain = !empty($learner['active']) && isset($learner['weights']['rain']);
        $rainFactor = $rawRainFactor = null;
        if ($salesEstimate !== null && !$learnerHasRain && $forecastRainyHours !== null && $forecastRainyHours >= $policy['wet_hours']
            && ($fit['rain']['days'] ?? 0) >= $policy['min_wet_samples'] && $fit['rain']['factor'] < 1) {
            $rawRainFactor = (float) $fit['rain']['factor'];
            $capped = max($rawRainFactor, 1 - $policy['rain_cap_pct'] / 100);
            if ($capped < 1) {
                $rainFactor = $capped;
                $salesEstimate = round($salesEstimate * $capped, 2);
            }
        }
        if ($salesEstimate !== null) {
            $salesEstimate = round($salesEstimate * (1 + $policy['calibration_pct'] / 100), 2);
        }
        $range = $fit['ranges'][$target->dayOfWeekIso] ?? $fit['ranges']['all'] ?? null;

        return [
            'date' => $target->toDateString(),
            'net_sales' => $salesEstimate,
            'weekday_baseline' => count($weekday) >= 2 ? $this->model->estimate($weekdaySales, $baseline) : null,
            'weather_source' => $hasLiveWeather ? 'forecast' : ($historicalRain !== null ? 'history' : 'unavailable'),
            'rain_chance' => $hasLiveWeather ? $weather['rain_chance'] : $historicalRain,
            'condition' => $hasLiveWeather ? $weather['condition'] : null,
            'payday_distance' => WeekdaySalesRank::paydayDistance($target),
            'sample_days' => count($weekday),
            'trend' => $trend,
            'range_low' => $range && $salesEstimate !== null ? round($salesEstimate * $range['low'], 2) : null,
            'range_high' => $range && $salesEstimate !== null ? round($salesEstimate * $range['high'], 2) : null,
            'special_day' => $special,
            'holiday' => $this->calendar->holiday($target),
            'uplift' => $uplift,
            'forecast_rainy_hours' => $forecastRainyHours,
            'rain_factor' => $rainFactor,
            'raw_rain_factor' => $rawRainFactor,
            'calibration_pct' => $policy['calibration_pct'],
            'tolerance_pct' => $policy['tolerance_pct'],
            'learned_factor' => $learnedFactor,
            'learned_from' => $learnedFactor === null ? [] : array_values(array_filter($features, fn ($f) => isset($learner['weights'][$f]))),
            'model' => $fit['mode'],
        ];
    }

    /** Dates an end-of-shift note marked unusual (closed early, short-staffed…), loaded once per request */
    private ?array $unusualDates = null;

    /** Training without the nights a note marked unusual: they say more about that night than about demand. */
    private function usual(array $training): array
    {
        return array_filter($training, fn ($day) => empty($day['unusual']));
    }

    /**
     * A product's daily units with its sold-out days lifted to at least its typical busy day (75th percentile of
     * its other days): the recorded count there is what stock allowed, so it would pull the suggestion down.
     */
    private function uncapSoldOut(int $productId, array $daily, array $soldOut): array
    {
        $capped = array_filter(array_keys($daily), fn ($date) => in_array($productId, $soldOut[$date] ?? [], true));
        $clean = array_values(array_diff_key($daily, array_flip($capped)));
        if ($capped === [] || count($clean) < 2) {
            return $daily;
        }
        sort($clean);
        $busy = $clean[(int) ceil(count($clean) * 0.75) - 1];
        foreach ($capped as $date) {
            $daily[$date] = max($daily[$date], $busy);
        }

        return $daily;
    }

    private function historicalRainChance(array $weekday, CarbonImmutable $target): ?float
    {
        $known = array_filter($weekday, fn ($day) => $day['rainy'] !== null);
        $season = array_filter($known, function ($day) use ($target) {
            $monthGap = abs($this->date($day['date'])->month - $target->month);

            return min($monthGap, 12 - $monthGap) <= 1;
        });
        $sample = count($season) >= 4 ? $season : $known;

        return count($sample) >= 4
            ? round(100 * count(array_filter($sample, fn ($day) => $day['rainy'])) / count($sample), 2)
            : null;
    }

    /**
     * Downloads the trading-hour weather of past service dates, 12 at a time, newest first. With $all, every
     * date still missing is fetched in one go. Returns the number of service dates and how many have weather.
     */
    public function warmForecastWeather(CarbonImmutable $now, bool $all = false): array
    {
        $dates = array_reverse(array_keys($this->productionSales($this->sales($now->startOfDay()))));
        $weather = $all ? $this->weather->serviceWeather($dates, $now) : $this->weather->trainingWeather($dates, $now);

        return ['dates' => count($dates), 'with_weather' => count(array_filter($weather, fn ($day) => ($day['rainy_hours'] ?? null) !== null))];
    }

    private function productionSales(array $sales): array
    {
        $history = [];
        foreach ($sales as $date => $day) {
            if ($day['receipts'] > 0 && $this->date($date)->dayOfWeekIso >= 5) {
                $history[$date] = $day['net'];
            }
        }
        ksort($history);

        return $history;
    }

    public function review(CarbonImmutable $date, CarbonImmutable $now): array
    {
        $selected = $date->toDateString();
        $lastWeek = $date->subWeek()->toDateString();
        $sales = $this->sales($now->startOfDay());
        $sameWeekday = array_filter($sales, fn ($row, $d) => $row['receipts'] > 0 &&
            $this->date($d)->dayOfWeekIso === $date->dayOfWeekIso, ARRAY_FILTER_USE_BOTH);
        $rank = WeekdaySalesRank::summarize(array_map(fn ($row) => $row['net'], $sameWeekday), $selected);
        $prior = array_values(array_filter(array_keys($sameWeekday), fn ($d) => $d < $selected));
        rsort($prior);
        $weather = $this->weather->serviceWeather(array_values(array_unique([$selected, $lastWeek, ...array_slice($prior, 0, 6)])), $now);
        // Crew from the HRIS (pay-period estimate) unless a figure was entered for the date
        $staffing = collect($this->staffing->forDates(array_keys($weather)))->map(fn ($row) => (object) $row);
        $payday = $this->payday($date);
        $rainy = $weather[$selected]['rainy'];
        $payPeers = array_values(array_filter($prior, fn ($d) => WeekdaySalesRank::nearPayday($this->date($d)) === WeekdaySalesRank::nearPayday($date)));
        $rainPeers = $rainy === null ? [] : array_values(array_filter($payPeers,
            fn ($d) => ($weather[$d]['rainy'] ?? null) === $rainy));
        $matched = $this->summarize($rainPeers, $sales);
        $payMatched = $this->summarize($payPeers, $sales);
        $differentPayday = array_values(array_diff($prior, $payPeers));
        $differentWeather = $rainy === null ? [] : array_values(array_filter($payPeers,
            fn ($d) => ($weather[$d]['rainy'] ?? null) === !$rainy));
        $net = $sales[$selected]['net'] ?? 0;
        $hasReceipts = ($sales[$selected]['receipts'] ?? 0) > 0;
        $staff = $staffing->get($selected);
        $staffPeers = array_values(array_filter($rainPeers, fn ($d) => $staffing->has($d)));
        $staffCompare = array_map(fn ($d) => $sales[$d]['net'] / (float) $staffing[$d]->staff_hours, $staffPeers);
        $previous = $sales[$lastWeek] ?? null;

        return [
            'date' => $selected, 'weekday' => $date->englishDayOfWeek, 'net_sales' => $net,
            'has_receipts' => $hasReceipts, 'payday' => $payday, 'weather' => $weather[$selected],
            'previous_week' => [
                'date' => $lastWeek, 'net_sales' => $previous['net'] ?? null,
                'change_pct' => $hasReceipts ? $this->change($net, $previous['net'] ?? null) : null,
                'payday' => $this->payday($this->date($lastWeek)), 'weather' => $weather[$lastWeek],
                'headcount' => $staffing->has($lastWeek) ? (float) $staffing[$lastWeek]->headcount : null,
                'staff_hours' => $staffing->has($lastWeek) ? (float) $staffing[$lastWeek]->staff_hours : null,
            ],
            'weekday_rank' => $rank,
            'near_payday' => WeekdaySalesRank::nearPayday($date),
            'payday_distance' => WeekdaySalesRank::paydayDistance($date),
            'lower_demand_signal' => !WeekdaySalesRank::nearPayday($date) && $rainy === true,
            'typical' => ['days' => $rank['days'], 'net' => $rank['typical_low'],
                'change_pct' => $hasReceipts && $rank['days'] >= 2 ? $this->change($net, $rank['typical_low']) : null],
            'same_payday_status' => $payMatched,
            'same_payday_and_weather' => $matched,
            'different_payday_status' => $this->summarize($differentPayday, $sales),
            'different_weather_same_payday' => $this->summarize($differentWeather, $sales),
            'staffing' => [
                'headcount' => $staff ? (float) $staff->headcount : null,
                'staff_hours' => $staff ? (float) $staff->staff_hours : null,
                'net_per_hour' => $staff && $hasReceipts ? round($net / (float) $staff->staff_hours, 2) : null,
                'matched_days' => count($staffCompare),
                'typical_per_hour' => count($staffCompare) >= 2 ? $this->median($staffCompare) : null,
                'fewer_staff' => $this->summarize($staff ? array_values(array_filter($staffPeers,
                    fn ($d) => $staffing[$d]->headcount < $staff->headcount)) : [], $sales),
                'more_staff' => $this->summarize($staff ? array_values(array_filter($staffPeers,
                    fn ($d) => $staffing[$d]->headcount > $staff->headcount)) : [], $sales),
                'typical_headcount' => count($staffPeers) >= 2 ? $this->median(array_map(fn ($d) => (float) $staffing[$d]->headcount, $staffPeers)) : null,
                'typical_staff_hours' => count($staffPeers) >= 2 ? $this->median(array_map(fn ($d) => (float) $staffing[$d]->staff_hours, $staffPeers)) : null,
            ],
        ];
    }

    /** Daily totals use the same payment ledger rules as the production forecast. */
    public function dailyNetSales(CarbonImmutable $from, CarbonImmutable $until): array
    {
        return $this->sales($until, $from);
    }

    private function sales(CarbonImmutable $until, ?CarbonImmutable $from = null): array
    {
        return DB::table('financial_transactions')->where('type', 'payment')
            ->where('transacted_at', '<', $until)
            ->when($from, fn ($query) => $query->where('transacted_at', '>=', $from))
            ->selectRaw('DATE(transacted_at) as day, SUM(amount) as net, SUM(CASE WHEN amount > 0 THEN 1 ELSE 0 END) as receipts')
            ->groupByRaw('DATE(transacted_at)')->get()
            ->mapWithKeys(fn ($row) => [$row->day => ['net' => round((float) $row->net, 2), 'receipts' => (int) $row->receipts]])->all();
    }

    private function summarize(array $dates, array $sales): array
    {
        return ['days' => count($dates), 'net' => $this->median(array_map(fn ($date) => $sales[$date]['net'], $dates))];
    }

    private function date(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date, StoreWeather::TIMEZONE);
    }

    private function payday(CarbonImmutable $date): bool
    {
        return in_array($date->day, [15, 30], true);
    }

    private function change(float $value, ?float $baseline): ?float
    {
        return $baseline > 0 ? round(($value / $baseline - 1) * 100, 1) : null;
    }

    private function median(array $values): ?float
    {
        if ($values === []) {
            return null;
        }

        sort($values);
        $middle = intdiv(count($values), 2);

        return round(count($values) % 2 ? $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2, 2);
    }
}
