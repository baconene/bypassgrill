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
 * Retrying toward the accuracy target: accuracy is 100% minus the average miss as a share of sales. When
 * a setup cannot reach TARGET_ACCURACY on the search dates, the learner retries with a more capable one
 * (factor pairs such as payday Saturdays, some-rain evenings, wider bounds, bigger steps) and stops at the
 * first that reaches it. When none does, it keeps the most accurate and says how close it came. It never
 * loops forever and never scores on the exam dates while searching. Daily sales carry noise no factor
 * explains, so forcing the target on the dates it learns from would only memorise that noise.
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

    /** Default accuracy to retry toward (share of sales); config services.forecast.target_accuracy overrides it */
    public const TARGET_ACCURACY = 0.9;

    /**
     * The setups tried in order, simplest first. Each retry runs the full learning-rate search again.
     * set: which factors it learns; min/max: bounds on the total correction; clip: largest single-date step.
     */
    private const ATTEMPTS = [
        ['name' => 'basic', 'label' => 'Weekday, payday, holidays, rain', 'set' => 'basic', 'min' => self::MIN_FACTOR, 'max' => self::MAX_FACTOR, 'clip' => self::MAX_STEP_ERROR, 'rates' => [0.02, 0.05, 0.1, 0.2]],
        ['name' => 'paired', 'label' => '+ factor pairs (payday by weekday, some rain)', 'set' => 'paired', 'min' => self::MIN_FACTOR, 'max' => self::MAX_FACTOR, 'clip' => self::MAX_STEP_ERROR, 'rates' => [0.02, 0.05, 0.1, 0.2]],
        ['name' => 'wide', 'label' => '+ wider correction bounds', 'set' => 'paired', 'min' => 0.6, 'max' => 1.5, 'clip' => self::MAX_STEP_ERROR, 'rates' => [0.02, 0.05, 0.1, 0.2]],
        ['name' => 'fast', 'label' => '+ bigger, faster steps', 'set' => 'paired', 'min' => 0.6, 'max' => 1.5, 'clip' => 0.8, 'rates' => [0.1, 0.2, 0.3, 0.45]],
    ];

    /** Plain-language names for the factors, for the forecast page */
    public const LABELS = [
        'base' => 'Overall level', 'wd:5' => 'Fridays', 'wd:6' => 'Saturdays', 'wd:7' => 'Sundays',
        'near_payday' => 'Near payday', 'holiday' => 'Holidays', 'long_weekend' => 'Long weekends',
        'payday_long_weekend' => 'Payday + long weekend', 'rain' => 'Rain through the evening',
        'drizzle' => 'Some rain in the evening', 'wd:1' => 'Mondays', 'wd:2' => 'Tuesdays', 'wd:3' => 'Wednesdays', 'wd:4' => 'Thursdays',
        'wd:1+payday' => 'Payday Mondays', 'wd:2+payday' => 'Payday Tuesdays', 'wd:3+payday' => 'Payday Wednesdays',
        'wd:4+payday' => 'Payday Thursdays', 'wd:5+payday' => 'Payday Fridays', 'wd:6+payday' => 'Payday Saturdays', 'wd:7+payday' => 'Payday Sundays',
    ];

    public function __construct(private ProductionDemandModel $model) {}

    /**
     * Learns the correction from the history, as the forecast in $base would have seen it.
     * $base: ['mode' => 'recency'|'level'|'baseline', 'half_life' => int, 'skip_sold_out' => bool].
     * $training must be keyed by date in date order.
     */
    public function train(array $training, array $base, ?float $target = null): array
    {
        $target ??= self::TARGET_ACCURACY;
        $count = count($this->rows($training, $base, 'basic'));
        $off = fn (string $reason) => [
            'active' => false, 'reason' => $reason, 'dates' => $count, 'weights' => [], 'factors' => [],
            'base_mae' => null, 'learned_mae' => null, 'rounds' => 0, 'learning_rate' => null, 'shrink' => null,
            'target' => round($target * 100, 1), 'target_met' => false, 'attempts' => [],
        ];
        if ($count < self::MIN_SEARCH_DATES + self::HOLDOUT) {
            return $off('Needs '.(self::MIN_SEARCH_DATES + self::HOLDOUT).' scored dates to learn from; has '.$count.'.');
        }
        $search = $count - self::HOLDOUT;

        // Retry with a more capable setup until the search dates reach the target, or the setups run out
        $best = null;
        $rounds = 0;
        $attempts = [];
        $rowsBySet = [];
        foreach (self::ATTEMPTS as $attempt) {
            $rows = $rowsBySet[$attempt['set']] ??= $this->rows($training, $base, $attempt['set']);
            $found = $this->search($rows, $attempt, $search, $rounds);
            $attempts[] = ['name' => $attempt['name'], 'label' => $attempt['label'], 'accuracy' => round($found['accuracy'] * 100, 1)];
            // A more complex setup must earn its place: it replaces the simpler one only if clearly better,
            // or if it is the first to reach the target
            $reaches = $found['accuracy'] >= $target && ($best === null || $best['accuracy'] < $target);
            if ($best === null || $reaches || $found['accuracy'] > $best['accuracy'] + 0.005) {
                $best = $found + ['attempt' => $attempt];
            }
            if ($best['accuracy'] >= $target) {
                break;
            }
        }

        // Exam: replay everything with the chosen setup and score only the holdout dates
        $attempt = $best['attempt'];
        $final = $this->replay($rowsBySet[$attempt['set']], $best['rate'], $best['shrink'], $search, $count, $attempt);
        $active = $final['learned_mae'] <= $final['base_mae'] * (1 - self::MIN_GAIN);
        $accuracy = $active ? $final['learned_accuracy'] : $final['base_accuracy'];

        return [
            'active' => $active,
            'reason' => $active ? null : 'The correction did not beat the plain forecast on the last '.self::HOLDOUT.' dates by '.round(self::MIN_GAIN * 100).'%, so it is off.',
            'dates' => $count,
            'holdout' => self::HOLDOUT,
            'base_mae' => round($final['base_mae'], 2),
            'learned_mae' => round($final['learned_mae'], 2),
            'gain_pct' => $final['base_mae'] > 0 ? round((1 - $final['learned_mae'] / $final['base_mae']) * 100, 1) : 0.0,
            'base_accuracy' => round($final['base_accuracy'] * 100, 1),
            'learned_accuracy' => round($final['learned_accuracy'] * 100, 1),
            'search_accuracy' => round($best['accuracy'] * 100, 1),
            'accuracy' => round($accuracy * 100, 1),
            'target' => round($target * 100, 1),
            'target_met' => $accuracy >= $target,
            'attempts' => $attempts,
            'setup' => $attempt['name'],
            'feature_set' => $attempt['set'],
            'min_factor' => $attempt['min'],
            'max_factor' => $attempt['max'],
            'rounds' => $rounds,
            'learning_rate' => $best['rate'],
            'shrink' => $best['shrink'],
            'weights' => $final['weights'],
            'factors' => $this->explain($final['weights'], $final['seen']),
        ];
    }

    /** Narrows in on the learning rate, for each shrink, until a round stops improving. Scores search dates only. */
    private function search(array $rows, array $attempt, int $search, int &$rounds): array
    {
        $best = null;
        foreach (self::SHRINKS as $shrink) {
            $rates = $attempt['rates'];
            $step = 2.0;
            $here = null;
            $previous = null;
            for ($round = 0; $round < self::MAX_ROUNDS; $round++) {
                $rounds++;
                foreach ($rates as $rate) {
                    $run = $this->replay($rows, $rate, $shrink, 0, $search, $attempt);
                    if ($here === null || $run['learned_mae'] < $here['mae'] - 1e-9) {
                        $here = ['mae' => $run['learned_mae'], 'accuracy' => $run['learned_accuracy'], 'rate' => $rate, 'shrink' => $shrink];
                    }
                }
                // Hit the spot: this round barely improved on the last one
                if ($previous !== null && $previous - $here['mae'] < $previous * self::CONVERGED) {
                    break;
                }
                $previous = $here['mae'];
                // Zoom in around the best rate so far, with a smaller step each round
                $step = sqrt($step);
                $rates = [round(max(0.002, $here['rate'] / $step), 4), round(min(0.6, $here['rate'] * $step), 4)];
            }
            if ($best === null || $here['mae'] < $best['mae'] - 1e-9) {
                $best = $here;
            }
        }

        return $best;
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

        return round(min($learner['max_factor'] ?? self::MAX_FACTOR, max($learner['min_factor'] ?? self::MIN_FACTOR, exp($sum))), 3);
    }

    /**
     * The factors a date has. $rainyHours is the observed hours for history, or the forecast's for a coming
     * date. Null means not known (replays), and then rain plays no part. $set 'paired' adds payday by weekday
     * and evenings with some rain.
     */
    public static function features(int $weekday, bool $nearPayday, ?string $special, ?float $rainyHours, string $set = 'basic'): array
    {
        $features = ['wd:'.$weekday];
        if ($nearPayday) {
            $features[] = 'near_payday';
            if ($set === 'paired') {
                $features[] = 'wd:'.$weekday.'+payday';
            }
        }
        if ($set === 'paired' && $rainyHours !== null && $rainyHours >= 3 && $rainyHours < ProductionDemandModel::WET_HOURS) {
            $features[] = 'drizzle';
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
    private function rows(array $training, array $base, string $set): array
    {
        $rows = [];
        $past = [];
        foreach ($training as $date => $day) {
            if (count($past) >= self::WARMUP && ($day['special'] ?? null) !== 'thirteenth_month'
                && ($estimate = $this->base($past, $day, $base)) > 0 && $day['net_sales'] > 0) {
                $rows[] = [
                    'actual' => (float) $day['net_sales'],
                    'base' => $estimate,
                    'features' => self::features($day['weekday'], (bool) $day['near_payday'], $day['special'] ?? null, $day['rainy_hours'] ?? null, $set),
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
    private function replay(array $rows, float $rate, float $shrink, int $scoreFrom, int $scoreTo, array $attempt): array
    {
        $weights = ['base' => 0.0];
        $seen = [];
        $baseError = $learnedError = $sold = 0.0;
        $scored = 0;
        foreach ($rows as $i => $row) {
            $active = ['base', ...$row['features']];
            $sum = 0.0;
            foreach ($active as $feature) {
                $sum += $weights[$feature] ?? 0.0;
            }
            $factor = min($attempt['max'], max($attempt['min'], exp($sum)));
            if ($i >= $scoreFrom && $i < $scoreTo) {
                $baseError += abs($row['actual'] - $row['base']);
                $learnedError += abs($row['actual'] - $row['base'] * $factor);
                $sold += $row['actual'];
                $scored++;
            }
            // The miss on a log scale, so a 10% miss counts the same on a slow or a busy night
            $miss = max(-$attempt['clip'], min($attempt['clip'], log($row['actual'] / $row['base']) - $sum));
            foreach ($active as $feature) {
                $weights[$feature] = (1 - $shrink) * ($weights[$feature] ?? 0.0) + $rate * $miss;
                $seen[$feature] = ($seen[$feature] ?? 0) + 1;
            }
        }

        return [
            'base_mae' => $scored ? $baseError / $scored : INF,
            'learned_mae' => $scored ? $learnedError / $scored : INF,
            // Accuracy: 1 minus the total miss as a share of total sales, so a busy night's miss weighs its size
            'base_accuracy' => $sold > 0 ? max(0.0, 1 - $baseError / $sold) : 0.0,
            'learned_accuracy' => $sold > 0 ? max(0.0, 1 - $learnedError / $sold) : 0.0,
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
