<?php

namespace App\Services;

/**
 * Feedback correction on top of the sales forecast. The forecast learns from its own misses.
 *
 * Walking forward through the sales history one service date at a time, it:
 *   1. forecasts the date the normal way, from earlier dates only;
 *   2. applies its current correction for that date's factors (weekday, near payday, holiday, long weekend,
 *      payday + long weekend, rain through the evening);
 *   3. compares that with what the date actually sold, and nudges the weight of every factor present
 *      that day toward the miss. A factor that keeps coming in high is pulled down, and one that keeps
 *      coming in low is pushed up.
 *
 * Each nudge only uses dates that came before it, so the history can be scored honestly. The nudge size
 * (learning rate) and how fast old lessons fade (shrink) are searched in a loop that narrows in on the
 * best setting until the back-test stops improving. That search only sees the older dates. The most recent
 * HOLDOUT dates are kept back as an exam: the correction goes live only if it beats the uncorrected
 * forecast there by MIN_GAIN. Otherwise it stays off and the forecast is unchanged.
 *
 * It is a feedback loop in the spirit of reinforcement learning (act, observe the outcome, adjust), but
 * deliberately small and explainable, with one weight per factor. With a few dozen dates a week, a bigger
 * model would learn the noise.
 */
class ForecastLearner
{
    /** Recent dates kept out of the search and used only to decide whether the correction goes live */
    public const HOLDOUT = 12;

    /** The correction must lower the holdout error by at least this share to be used */
    public const MIN_GAIN = 0.03;

    /** Dates the base forecast needs before it is scored, and dates the search needs to be meaningful */
    private const WARMUP = 6;

    private const MIN_SEARCH_DATES = 16;

    /** A single date can move a weight by at most this much (log scale), so one odd night cannot swing it */
    private const MAX_STEP_ERROR = 0.5;

    /** The total correction stays within these bounds */
    public const MIN_FACTOR = 0.75;

    public const MAX_FACTOR = 1.3;

    /** Search stops when a round improves the error by less than this share, or after MAX_ROUNDS */
    private const CONVERGED = 0.0025;

    private const MAX_ROUNDS = 12;

    private const SHRINKS = [0.0, 0.02, 0.05];

    /** Plain-language names for the factors, for the forecast page */
    public const LABELS = [
        'base' => 'Overall level', 'wd:5' => 'Fridays', 'wd:6' => 'Saturdays', 'wd:7' => 'Sundays',
        'near_payday' => 'Near payday', 'holiday' => 'Holidays', 'long_weekend' => 'Long weekends',
        'payday_long_weekend' => 'Payday + long weekend', 'rain' => 'Rain through the evening',
    ];

    public function __construct(private ProductionDemandModel $model) {}

    /**
     * Learns the correction from the history, as the forecast in $base would have seen it.
     * $base: ['mode' => 'recency'|'level'|'baseline', 'half_life' => int, 'skip_sold_out' => bool].
     * $training must be keyed by date in date order.
     */
    public function train(array $training, array $base): array
    {
        $rows = $this->rows($training, $base);
        $count = count($rows);
        $off = fn (string $reason) => [
            'active' => false, 'reason' => $reason, 'dates' => $count, 'weights' => [], 'factors' => [],
            'base_mae' => null, 'learned_mae' => null, 'rounds' => 0, 'learning_rate' => null, 'shrink' => null,
        ];
        if ($count < self::MIN_SEARCH_DATES + self::HOLDOUT) {
            return $off('Needs '.(self::MIN_SEARCH_DATES + self::HOLDOUT).' scored dates to learn from; has '.$count.'.');
        }

        // Search (older dates only): narrow in on the learning rate, for each shrink, until it stops improving
        $search = $count - self::HOLDOUT;
        $best = null;
        $rounds = 0;
        foreach (self::SHRINKS as $shrink) {
            $rates = [0.02, 0.05, 0.1, 0.2];
            $step = 2.0;
            $here = null;
            $previous = null;
            for ($round = 0; $round < self::MAX_ROUNDS; $round++) {
                $rounds++;
                foreach ($rates as $rate) {
                    $mae = $this->replay($rows, $rate, $shrink, 0, $search)['learned_mae'];
                    if ($here === null || $mae < $here['mae'] - 1e-9) {
                        $here = ['mae' => $mae, 'rate' => $rate, 'shrink' => $shrink];
                    }
                }
                // Hit the spot: this round barely improved on the last one
                if ($previous !== null && $previous - $here['mae'] < $previous * self::CONVERGED) {
                    break;
                }
                $previous = $here['mae'];
                // Zoom in around the best rate so far, with a smaller step each round
                $step = sqrt($step);
                $rates = [round(max(0.002, $here['rate'] / $step), 4), round(min(0.5, $here['rate'] * $step), 4)];
            }
            if ($best === null || $here['mae'] < $best['mae'] - 1e-9) {
                $best = $here;
            }
        }

        // Exam: replay everything with the chosen setting and score only the holdout dates
        $final = $this->replay($rows, $best['rate'], $best['shrink'], $search, $count);
        $active = $final['learned_mae'] <= $final['base_mae'] * (1 - self::MIN_GAIN);

        return [
            'active' => $active,
            'reason' => $active ? null : 'The correction did not beat the plain forecast on the last '.self::HOLDOUT.' dates by '.round(self::MIN_GAIN * 100).'%, so it is off.',
            'dates' => $count,
            'holdout' => self::HOLDOUT,
            'base_mae' => round($final['base_mae'], 2),
            'learned_mae' => round($final['learned_mae'], 2),
            'gain_pct' => $final['base_mae'] > 0 ? round((1 - $final['learned_mae'] / $final['base_mae']) * 100, 1) : 0.0,
            'rounds' => $rounds,
            'learning_rate' => $best['rate'],
            'shrink' => $best['shrink'],
            'weights' => $final['weights'],
            'factors' => $this->explain($final['weights'], $final['seen']),
        ];
    }

    /** The correction for a date with these factors: 1.0 when the learner is off */
    public function correction(array $learner, array $features): float
    {
        if (empty($learner['active'])) {
            return 1.0;
        }
        $sum = $learner['weights']['base'] ?? 0.0;
        foreach ($features as $feature) {
            $sum += $learner['weights'][$feature] ?? 0.0;
        }

        return round(min(self::MAX_FACTOR, max(self::MIN_FACTOR, exp($sum))), 3);
    }

    /**
     * The factors a date has. $rainyHours is the observed hours for history, or the forecast's for a coming
     * date. Null means not known (replays), and then rain plays no part.
     */
    public static function features(int $weekday, bool $nearPayday, ?string $special, ?float $rainyHours): array
    {
        $features = ['wd:'.$weekday];
        if ($nearPayday) {
            $features[] = 'near_payday';
        }
        if (in_array($special, ['holiday', 'long_weekend', 'payday_long_weekend'], true)) {
            $features[] = $special;
        }
        if ($rainyHours !== null && $rainyHours >= ProductionDemandModel::WET_HOURS) {
            $features[] = 'rain';
        }

        return $features;
    }

    /**
     * The base forecast for every date from earlier dates only (it does not depend on the learning rate, so it
     * is computed once), with the date's factors and actual sales. December bonus-season dates are left out:
     * the season uplift handles them, and learning from them would count the bonus twice.
     */
    private function rows(array $training, array $base): array
    {
        $rows = [];
        $past = [];
        foreach ($training as $date => $day) {
            if (count($past) >= self::WARMUP && ($day['special'] ?? null) !== 'thirteenth_month'
                && ($estimate = $this->base($past, $day, $base)) > 0 && $day['net_sales'] > 0) {
                $rows[] = [
                    'actual' => (float) $day['net_sales'],
                    'base' => $estimate,
                    'features' => self::features($day['weekday'], (bool) $day['near_payday'], $day['special'] ?? null, $day['rainy_hours'] ?? null),
                ];
            }
            $past[$date] = $day;
        }

        return $rows;
    }

    private function base(array $past, array $day, array $base): ?float
    {
        $same = array_column(array_filter($past, fn ($d) => $d['weekday'] === $day['weekday']), 'net_sales');
        $average = count($same) >= 2 ? array_sum($same) / count($same) : null;

        return match ($base['mode'] ?? 'baseline') {
            'recency' => $this->model->recencyEstimate($past, $day['weekday'], (string) $day['date'], (int) ($base['half_life'] ?? 21), (bool) ($base['skip_sold_out'] ?? false)) ?? $average,
            'level' => $this->model->levelEstimate($past, $day['weekday']) ?? $average,
            default => $average,
        };
    }

    /**
     * One pass through the dates in order: predict with the current weights, then learn from the miss.
     * Errors are averaged over rows [$scoreFrom, $scoreTo). The weights keep learning through every row.
     */
    private function replay(array $rows, float $rate, float $shrink, int $scoreFrom, int $scoreTo): array
    {
        $weights = ['base' => 0.0];
        $seen = [];
        $baseError = $learnedError = 0.0;
        $scored = 0;
        foreach ($rows as $i => $row) {
            $active = ['base', ...$row['features']];
            $sum = 0.0;
            foreach ($active as $feature) {
                $sum += $weights[$feature] ?? 0.0;
            }
            $factor = min(self::MAX_FACTOR, max(self::MIN_FACTOR, exp($sum)));
            if ($i >= $scoreFrom && $i < $scoreTo) {
                $baseError += abs($row['actual'] - $row['base']);
                $learnedError += abs($row['actual'] - $row['base'] * $factor);
                $scored++;
            }
            // The miss on a log scale, so a 10% miss counts the same on a slow or a busy night
            $miss = max(-self::MAX_STEP_ERROR, min(self::MAX_STEP_ERROR, log($row['actual'] / $row['base']) - $sum));
            foreach ($active as $feature) {
                $weights[$feature] = (1 - $shrink) * ($weights[$feature] ?? 0.0) + $rate * $miss;
                $seen[$feature] = ($seen[$feature] ?? 0) + 1;
            }
        }

        return [
            'base_mae' => $scored ? $baseError / $scored : INF,
            'learned_mae' => $scored ? $learnedError / $scored : INF,
            'weights' => array_map(fn ($w) => round($w, 5), $weights),
            'seen' => $seen,
        ];
    }

    /** What each factor ended up doing, as "Saturdays +6% from 18 dates", biggest effect first */
    private function explain(array $weights, array $seen): array
    {
        $factors = [];
        foreach (self::LABELS as $feature => $label) {
            if (!isset($weights[$feature]) || ($seen[$feature] ?? 0) < 3) {
                continue;
            }
            $effect = exp($weights[$feature]) - 1;
            if (abs($effect) >= 0.01) {
                $factors[] = ['factor' => $feature, 'label' => $label, 'effect_pct' => round($effect * 100, 1), 'dates' => $seen[$feature]];
            }
        }
        usort($factors, fn ($a, $b) => abs($b['effect_pct']) <=> abs($a['effect_pct']));

        return $factors;
    }
}
