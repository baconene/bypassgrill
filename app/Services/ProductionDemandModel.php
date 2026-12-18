<?php

namespace App\Services;

class ProductionDemandModel
{
    // Pulls a learned uplift toward "no change" until there are enough examples of that kind of day
    private const UPLIFT_SHRINK = 4;

    private const BIAS_SHRINK = 6;

    // A tuned model must beat the plain weekday average by this much in the back-test, or the average is used.
    // With a few dozen test days, smaller wins are mostly luck.
    private const MIN_IMPROVEMENT = 0.03;

    // Among settings within this margin of the best, the simplest wins
    private const TIE_MARGIN = 0.01;

    // Recent sales days (all weekdays) that set the current level for the trend-aware forecast
    public const RECENT_DAYS = 12;

    /** Share of the trend in the level forecast; the rest is the plain weekday average, which keeps it steady. */
    public const LEVEL_WEIGHT = 0.7;

    /**
     * Recency settings the v5 tuner tries: days until a past service date counts half, and whether sold-out days
     * (an ingredient ran out with service time left, so sales were capped by stock, not demand) are left out.
     */
    public const RECENCY_HALF_LIVES = [14, 21, 28];

    private const KINDS = [
        'none' => [],
        'peaks' => ['payday_long_weekend', 'long_weekend', 'holiday'],
        'all' => HolidayCalendar::SPECIAL_DAYS,
    ];

    /**
     * Every combination the tuner tries. half_life: days until a past week counts half (null = all weeks equal);
     * kinds: which special days get a learned uplift; cap: limit extreme days; bias: correct running under/over;
     * blend: share of the tuned estimate, the rest is the weekday average; rain: weight for matching weather.
     */
    public static function candidates(): array
    {
        $candidates = [];
        foreach ([null, 56, 28] as $halfLife) {
            foreach (array_keys(self::KINDS) as $kinds) {
                foreach ([false, true] as $cap) {
                    foreach ([false, true] as $bias) {
                        foreach ([0.5, 1.0] as $blend) {
                            foreach ([1, 2] as $rain) {
                                $candidates[] = compact('halfLife', 'kinds', 'cap', 'bias', 'blend', 'rain');
                            }
                        }
                    }
                }
            }
        }

        return array_map(fn ($c) => [
            'half_life' => $c['halfLife'], 'kinds' => $c['kinds'], 'cap' => $c['cap'],
            'bias' => $c['bias'], 'blend' => $c['blend'], 'rain' => $c['rain'],
        ], $candidates);
    }

    /**
     * Tunes the forecast on this history. Walks forward through the days, predicting each from earlier days
     * only, with the plain weekday average, the older payday/rain matching ("context"), and every tuned
     * setting. The lowest recent error wins, provided it clearly beats the weekday average.
     */
    public function validate(array $days): array
    {
        $candidates = self::candidates();
        $history = $all = [];
        $baseErrors = $contextErrors = $levelErrors = [];
        $levelRatios = [];
        $errors = $residuals = array_fill(0, count($candidates), []);
        $recency = self::recencyCandidates($days);
        $recencyErrors = $recencyRatios = array_fill(0, count($recency), []);

        foreach ($days as $day) {
            $weekday = $day['weekday'];
            $past = $history[$weekday] ?? [];
            if (count($past) >= 3) {
                $sales = array_column($past, 'net_sales', 'date');
                $baseline = $this->estimate($sales, array_fill_keys(array_keys($past), 1));
                $baseErrors[] = abs($day['net_sales'] - $baseline);
                $level = $this->levelEstimate($all, $weekday) ?? $baseline;
                $levelErrors[] = abs($day['net_sales'] - $level);
                if ($level > 0) {
                    $levelRatios[$weekday][] = $day['net_sales'] / $level;
                }
                foreach ($recency as $r => $setting) {
                    $estimate = $this->recencyEstimate($all, $weekday, $day['date'], $setting['half_life'], $setting['skip_sold_out']) ?? $baseline;
                    $recencyErrors[$r][] = abs($day['net_sales'] - $estimate);
                    if ($estimate > 0) {
                        $recencyRatios[$r][$weekday][] = $day['net_sales'] / $estimate;
                    }
                }
                $contextErrors[] = abs($day['net_sales'] - $this->estimate($sales, $this->weights($past, $day, true)));
                $uplifts = array_map(fn ($kinds) => $kinds === [] ? [] : $this->uplifts($all, $kinds), self::KINDS);

                $prepared = array_map(fn ($u) => $this->prepare($past, $day['date'], $u), $uplifts);
                $bases = [];
                foreach ($candidates as $i => $config) {
                    // Settings that differ only in blend or bias share the same base estimate
                    $key = $config['kinds'].'|'.$config['half_life'].'|'.(int) $config['cap'].'|'.$config['rain'];
                    $bases[$key] ??= $this->combine($prepared[$config['kinds']], $config, $day['rainy']);
                    $special = $day['special'] ?? null;
                    $uplift = $special === null ? 1.0 : ($uplifts[$config['kinds']][$special]['uplift'] ?? 1.0);
                    $raw = $bases[$key] === null ? null : round($bases[$key] * $uplift, 2);
                    $tuned = $raw * ($config['bias'] ? $this->bias($residuals[$i]) : 1.0);
                    $errors[$i][] = abs($day['net_sales'] - ($config['blend'] * $tuned + (1 - $config['blend']) * $baseline));
                    if ($raw > 0) {
                        $residuals[$i][] = $day['net_sales'] / $raw;
                    }
                }
            }
            $history[$weekday][$day['date']] = $day;
            $all[$day['date']] = $day;
        }

        $mae = fn (array $list) => $list === [] ? null : array_sum($recent = array_slice($list, -28)) / count($recent);
        $weekdayMae = $mae($baseErrors);
        $contextMae = $mae($contextErrors);
        $levelMae = $mae($levelErrors);
        $tested = count(array_slice($baseErrors, -28));

        // Best recency setting. Leaving sold-out days out must clearly help: on a near-tie, keeping every day wins.
        $recencyBest = null;
        $recencyMae = null;
        if ($baseErrors !== []) {
            $scores = array_map($mae, $recencyErrors);
            $recencyBest = array_keys($scores, min($scores))[0];
            $keepAll = array_filter($scores, fn ($r) => !$recency[$r]['skip_sold_out'], ARRAY_FILTER_USE_KEY);
            $keepAllBest = array_keys($keepAll, min($keepAll))[0];
            if ($keepAll[$keepAllBest] <= $scores[$recencyBest] * (1 + self::TIE_MARGIN)) {
                $recencyBest = $keepAllBest;
            }
            $recencyMae = $scores[$recencyBest];
        }

        $best = null;
        $bestMae = INF;
        if ($tested >= 6) {
            $scores = array_map($mae, $errors);
            $lowest = min($scores);
            foreach ($candidates as $i => $config) {
                if ($scores[$i] <= $lowest * (1 + self::TIE_MARGIN)
                    && ($best === null || $this->complexity($config) < $this->complexity($candidates[$best]))) {
                    $best = $i;
                }
            }
            $bestMae = $scores[$best];
        }

        $mode = 'baseline';
        if ($tested >= 6) {
            $threshold = $weekdayMae * (1 - self::MIN_IMPROVEMENT);
            if ($bestMae < $threshold && $bestMae <= $contextMae) {
                $mode = 'factors';
            } elseif ($contextMae < $threshold) {
                $mode = 'context';
            }
        }

        return [
            'mode' => $mode,
            'use_context' => $mode !== 'baseline',
            'test_days' => $tested,
            'weekday_mae' => $weekdayMae === null ? null : round($weekdayMae, 2),
            'context_mae' => $contextMae === null ? null : round($contextMae, 2),
            'factor_mae' => $best === null ? null : round($bestMae, 2),
            'level_mae' => $levelMae === null ? null : round($levelMae, 2),
            'ranges' => $this->ranges($levelRatios),
            'recency_mae' => $recencyMae === null ? null : round($recencyMae, 2),
            'recency' => $recencyBest === null ? null : $recency[$recencyBest],
            'recency_ranges' => $recencyBest === null ? [] : $this->ranges($recencyRatios[$recencyBest]),
            'sold_out_days' => count(array_filter($days, fn ($day) => !empty($day['sold_out']))),
            'config' => $best === null ? null : $candidates[$best],
            'bias' => $best === null || !$candidates[$best]['bias'] ? 1.0 : round($this->bias($residuals[$best]), 3),
            'tested_settings' => count($candidates),
        ];
    }

    /**
     * Trend-aware estimate: the average of the most recent sales days (any weekday) sets the current level, and
     * the weekday's long-run share of sales sets the shape. Follows a store that is speeding up or slowing down,
     * where an all-history weekday average lags behind. Blended with the weekday average (LEVEL_WEIGHT) so one
     * slow or busy fortnight does not swing it too far. $past must be in date order.
     */
    public function levelEstimate(array $past, int $weekday): ?float
    {
        $sales = array_column(array_values($past), 'net_sales');
        $same = array_column(array_filter($past, fn ($day) => $day['weekday'] === $weekday), 'net_sales');
        if (count($same) < 2 || count($sales) < 6) {
            return null;
        }

        $overall = array_sum($sales) / count($sales);
        $recent = array_slice($sales, -self::RECENT_DAYS);
        $level = array_sum($recent) / count($recent);

        $weekdayAverage = array_sum($same) / count($same);
        if ($overall <= 0) {
            return null;
        }

        return round(self::LEVEL_WEIGHT * $level * $weekdayAverage / $overall + (1 - self::LEVEL_WEIGHT) * $weekdayAverage, 2);
    }

    /**
     * Recency settings in order of preference (steadiest and simplest first), so near-ties keep the plainer one.
     * Leaving sold-out days out is only tried when the history has some.
     *
     * @return list<array{half_life: int, skip_sold_out: bool}>
     */
    public static function recencyCandidates(array $days): array
    {
        $halfLives = array_reverse(self::RECENCY_HALF_LIVES);
        $skips = array_filter($days, fn ($day) => !empty($day['sold_out'])) === [] ? [false] : [false, true];
        $candidates = [];
        foreach ($skips as $skip) {
            foreach ($halfLives as $halfLife) {
                $candidates[] = ['half_life' => $halfLife, 'skip_sold_out' => $skip];
            }
        }

        return $candidates;
    }

    /**
     * Recency-weighted estimate (v5): every past service date, scaled to a weekday-neutral level by its weekday's
     * usual share of sales, is averaged with weights that halve every $halfLife days back from the target. The
     * target weekday's share turns that level back into a forecast. Unlike v4 (a flat 12-day window blended 70/30
     * with the all-history average), the level follows a trend smoothly with no cliff when a day leaves the window.
     * Sold-out days undercount demand; with $skipSoldOut they are left out of both the level and the shares.
     * $past must be keyed by date in date order.
     */
    public function recencyEstimate(array $past, int $weekday, string $target, int $halfLife, bool $skipSoldOut = false): ?float
    {
        if ($skipSoldOut) {
            $kept = array_filter($past, fn ($day) => empty($day['sold_out']));
            // Too few clean days: fall back to all of them rather than forecast nothing
            $past = count($kept) >= 6 ? $kept : $past;
        }
        $sales = array_column(array_values($past), 'net_sales');
        $byWeekday = [];
        foreach ($past as $day) {
            $byWeekday[$day['weekday']][] = (float) $day['net_sales'];
        }
        if (count($byWeekday[$weekday] ?? []) < 2 || count($sales) < 6) {
            return null;
        }

        $overall = array_sum($sales) / count($sales);
        if ($overall <= 0) {
            return null;
        }
        $share = array_map(fn ($list) => array_sum($list) / count($list) / $overall, $byWeekday);

        $targetDay = self::dayNumber($target);
        $total = $weights = 0.0;
        foreach ($past as $date => $day) {
            if ($share[$day['weekday']] <= 0) {
                continue;
            }
            $weight = 0.5 ** (max(0, $targetDay - self::dayNumber((string) $date)) / $halfLife);
            $total += $weight * $day['net_sales'] / $share[$day['weekday']];
            $weights += $weight;
        }

        return $weights > 0 ? round($total / $weights * $share[$weekday], 2) : null;
    }

    /** Rain through this many service hours or more makes a rain-all-evening night. */
    public const WET_HOURS = 6;

    /**
     * How a night with rain through the service hours sells against the forecast, learned walk-forward: each past
     * date with observed weather is predicted from earlier dates (recency estimate), and the typical actual ÷
     * forecast on rain-all-evening nights is shrunk toward 1 while examples are few. Applied only when the hourly
     * forecast expects such a night; dry nights are left alone so the adjustment can only lower a forecast.
     *
     * @return array{factor: float, days: int}
     */
    public function rainFactor(array $days, int $halfLife = 21, int $wetHours = self::WET_HOURS): array
    {
        $wet = [];
        $past = [];
        foreach ($days as $date => $day) {
            if (($day['rainy_hours'] ?? null) !== null && count($past) >= 6
                && ($estimate = $this->recencyEstimate($past, $day['weekday'], (string) $date, $halfLife)) > 0
                && $day['rainy_hours'] >= $wetHours) {
                $wet[] = $day['net_sales'] / $estimate;
            }
            $past[$date] = $day;
        }
        $n = count($wet);
        if ($n === 0) {
            return ['factor' => 1.0, 'days' => 0];
        }
        $factor = 1 + ($this->median($wet) - 1) * $n / ($n + self::UPLIFT_SHRINK);

        return ['factor' => round(min(1.0, max(0.6, $factor)), 3), 'days' => $n];
    }

    /**
     * The uplift for a seasonal tag that may have no history yet (the December 13th-month / bonus season). Once
     * there are 3+ past dates with the tag it learns the real uplift (actual ÷ recency forecast, shrunk toward 1
     * like any other); until then it uses the admin-set starting uplift, since the forecast has nothing to learn
     * from. $training must be keyed by date in date order.
     *
     * @return array{factor: float, days: int, source: string}
     */
    public function seasonalUplift(array $training, string $tag, float $startingUplift, int $halfLife = 21): array
    {
        $ratios = [];
        $past = [];
        foreach ($training as $date => $day) {
            if (($day['special'] ?? null) === $tag && count($past) >= 6
                && ($estimate = $this->recencyEstimate($past, $day['weekday'], (string) $date, $halfLife)) > 0) {
                $ratios[] = $day['net_sales'] / $estimate;
            }
            $past[$date] = $day;
        }
        $n = count($ratios);
        if ($n >= 3) {
            $factor = 1 + ($this->median($ratios) - 1) * $n / ($n + self::UPLIFT_SHRINK);

            return ['factor' => round(min(2.0, max(0.6, $factor)), 3), 'days' => $n, 'source' => 'learned'];
        }

        return ['factor' => round(min(2.0, max(0.6, $startingUplift)), 3), 'days' => $n, 'source' => 'starting'];
    }

    /**
     * The likely range around a forecast, from how far past days landed from it (actual ÷ forecast): the 20th to
     * 80th percentile, so about 6 in 10 days fall inside. Per weekday once it has 6 examples, else all days.
     *
     * @return array<int|string, array{low: float, high: float, days: int}>
     */
    private function ranges(array $ratiosByWeekday): array
    {
        $all = array_merge(...array_values($ratiosByWeekday ?: [[]]));
        $band = function (array $ratios) {
            sort($ratios);
            $at = fn (float $p) => $ratios[(int) floor($p * (count($ratios) - 1))];

            return ['low' => round($at(0.2), 3), 'high' => round($at(0.8), 3), 'days' => count($ratios)];
        };

        $ranges = count($all) >= 6 ? ['all' => $band($all)] : [];
        foreach ($ratiosByWeekday as $weekday => $ratios) {
            if (count($ratios) >= 6) {
                $ranges[$weekday] = $band($ratios);
            }
        }

        return $ranges;
    }

    public function weights(array $history, array $target, bool $useContext): array
    {
        $weights = [];
        foreach ($history as $date => $day) {
            $weight = 1;
            if ($useContext) {
                $weight += $day['near_payday'] === $target['near_payday'] ? 1 : 0;
                $weight += $target['rainy'] !== null && $day['rainy'] === $target['rainy'] ? 2 : 0;
            }
            $weights[$date] = $weight;
        }

        return $weights;
    }

    public function estimate(array $values, array $weights): ?float
    {
        $total = $count = 0;
        foreach ($values as $date => $value) {
            $weight = $weights[$date] ?? 0;
            $total += $value * $weight;
            $count += $weight;
        }

        return $count > 0 ? round($total / $count, 2) : null;
    }

    /**
     * How much busier each kind of special day is than a regular day of the same weekday, learned from history.
     * Each day is compared with the median of the other days on its weekday; an uplift is the typical ratio of
     * that kind of day over the typical ratio of regular days, shrunk toward 1 while examples are few.
     * "observed" is the unshrunk ratio, used to scale past special days back to a regular day.
     *
     * @return array<string, array{uplift: float, observed: float, days: int}>
     */
    public function uplifts(array $history, array $kinds = HolidayCalendar::SPECIAL_DAYS): array
    {
        $byWeekday = [];
        foreach ($history as $day) {
            $byWeekday[$day['weekday']][$day['date']] = (float) $day['net_sales'];
        }

        $ratios = [];
        foreach ($history as $day) {
            $others = $byWeekday[$day['weekday']];
            unset($others[$day['date']]);
            $typical = count($others) >= 2 ? $this->median(array_values($others)) : null;
            if ($typical > 0) {
                $kind = in_array($day['special'] ?? null, $kinds, true) ? $day['special'] : 'regular';
                $ratios[$kind][] = $day['net_sales'] / $typical;
            }
        }

        $regular = isset($ratios['regular']) ? $this->median($ratios['regular']) : 1.0;
        $uplifts = [];
        foreach ($kinds as $kind) {
            $n = count($ratios[$kind] ?? []);
            $raw = $n > 0 && $regular > 0 ? $this->median($ratios[$kind]) / $regular : 1.0;
            $uplift = 1 + ($raw - 1) * $n / ($n + self::UPLIFT_SHRINK);
            $uplifts[$kind] = [
                'uplift' => round(min(2.0, max(0.6, $uplift)), 3),
                'observed' => round(min(2.5, max(0.5, $raw)), 3),
                'days' => $n,
            ];
        }

        return $uplifts;
    }

    /**
     * The tuned estimate: past same-weekday sales scaled back to a regular day (removing the uplift observed for
     * their kind of day), optionally capped, weighted by recency and matching weather, then the target's uplift.
     *
     * @return array{base: ?float, uplift: float, estimate: ?float}
     */
    public function factorEstimate(array $sameWeekday, string $target, ?string $special, array $uplifts, ?bool $rainy, array $config): array
    {
        $uplift = $special === null ? 1.0 : ($uplifts[$special]['uplift'] ?? 1.0);
        if (count($sameWeekday) < 2) {
            return ['base' => null, 'uplift' => $uplift, 'estimate' => null];
        }

        $base = $this->combine($this->prepare($sameWeekday, $target, $uplifts), $config, $rainy);

        return ['base' => $base, 'uplift' => $uplift, 'estimate' => $base === null ? null : round($base * $uplift, 2)];
    }

    /** Past days scaled back to a regular day, with their age in days and weather, ready for any setting. */
    private function prepare(array $sameWeekday, string $target, array $uplifts): array
    {
        $targetDay = self::dayNumber($target);
        $rows = [];
        foreach ($sameWeekday as $date => $day) {
            $own = $day['special'] ?? null;
            $rows[] = [
                $day['net_sales'] / ($own === null ? 1.0 : ($uplifts[$own]['observed'] ?? 1.0)),
                abs($targetDay - self::dayNumber((string) $date)),
                $day['rainy'] ?? null,
            ];
        }

        return $rows;
    }

    private function combine(array $rows, array $config, ?bool $rainy): ?float
    {
        if ($rows === []) {
            return null;
        }

        $low = $high = null;
        if ($config['cap'] && count($rows) >= 4) {
            $typical = $this->median(array_column($rows, 0));
            [$low, $high] = [$typical * 0.6, $typical * 1.5];
        }

        $total = $count = 0.0;
        foreach ($rows as [$value, $age, $wasRainy]) {
            $weight = $config['half_life'] === null ? 1.0 : 0.5 ** ($age / $config['half_life']);
            if ($rainy !== null && $wasRainy === $rainy) {
                $weight *= $config['rain'];
            }
            $total += ($low === null ? $value : min($high, max($low, $value))) * $weight;
            $count += $weight;
        }

        return $count > 0 ? round($total / $count, 2) : null;
    }

    private static function dayNumber(string $date): int
    {
        static $cache = [];

        return $cache[$date] ??= intdiv(strtotime(substr($date, 0, 10).' 00:00:00 UTC'), 86400);
    }

    /** Corrects a forecast that tends to run under or over: the recent typical actual ÷ forecast, shrunk and capped. */
    public function bias(array $ratios): float
    {
        $recent = array_slice($ratios, -12);
        if (count($recent) < 6) {
            return 1.0;
        }

        $n = count($recent);
        $bias = 1 + ($this->median($recent) - 1) * $n / ($n + self::BIAS_SHRINK);

        return min(1.15, max(0.85, $bias));
    }

    public static function kinds(string $name): array
    {
        return self::KINDS[$name];
    }

    /** Plain-language summary of a tuned setting, for the forecast page. */
    public static function describe(array $config): string
    {
        $parts = [
            $config['half_life'] === null ? 'all weeks count equally' : 'recent weeks count more (half weight after '.round($config['half_life'] / 7).' weeks)',
            match ($config['kinds']) {
                'none' => 'no special-day adjustment',
                'peaks' => 'adjusts for long weekends and holidays',
                default => 'adjusts for long weekends, holidays and paydays',
            },
        ];
        if ($config['cap']) {
            $parts[] = 'one-off days capped';
        }
        if ($config['bias']) {
            $parts[] = 'corrects running high or low';
        }
        if ($config['rain'] > 1) {
            $parts[] = 'matches rainy or dry days';
        }
        if ($config['blend'] < 1) {
            $parts[] = 'averaged with the plain weekday average';
        }

        return ucfirst(implode(', ', $parts)).'.';
    }

    private function complexity(array $config): int
    {
        return ($config['half_life'] !== null ? 1 : 0) + ['none' => 0, 'peaks' => 1, 'all' => 2][$config['kinds']]
            + (int) $config['cap'] + (int) $config['bias'] + ($config['rain'] > 1 ? 1 : 0) + ($config['blend'] < 1 ? 1 : 0);
    }

    private function median(array $values): float
    {
        sort($values);
        $middle = intdiv(count($values), 2);

        return count($values) % 2 ? $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
    }
}
