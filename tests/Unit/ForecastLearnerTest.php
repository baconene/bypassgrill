<?php

namespace Tests\Unit;

use App\Services\ForecastLearner;
use App\Services\ProductionDemandModel;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class ForecastLearnerTest extends TestCase
{
    private function learner(): ForecastLearner
    {
        return new ForecastLearner(new ProductionDemandModel);
    }

    /**
     * Fri/Sat/Sun service dates for $weeks weeks. $sales(index, weekday) returns
     * [net_sales, near_payday, rainy_hours].
     */
    private function history(int $weeks, callable $sales): array
    {
        $training = [];
        $i = 0;
        for ($w = 0; $w < $weeks; $w++) {
            foreach ([5, 6, 7] as $weekday) {
                $date = CarbonImmutable::parse('2026-05-01')->addWeeks($w)->addDays($weekday - 5)->toDateString();
                [$net, $payday, $rain] = $sales($i++, $weekday);
                $training[$date] = ['date' => $date, 'weekday' => $weekday, 'net_sales' => $net, 'near_payday' => $payday,
                    'special' => null, 'rainy' => $rain === null ? null : $rain >= 6, 'rainy_hours' => $rain, 'sold_out' => false];
            }
        }

        return $training;
    }

    private const BASE = ['mode' => 'recency', 'half_life' => 21, 'skip_sold_out' => false];

    public function test_it_learns_a_payday_lift_the_plain_forecast_misses(): void
    {
        mt_srand(7);
        $level = [5 => 9000, 6 => 12000, 7 => 10000];
        // Every other week is a payday week and sells 30% more; ±4% noise otherwise
        $payWeek = fn ($i) => intdiv($i, 3) % 2 === 0;
        $training = $this->history(24, fn ($i, $wd) => [
            round($level[$wd] * ($payWeek($i) ? 1.3 : 1.0) * (1 + mt_rand(-40, 40) / 1000), 2), $payWeek($i), null,
        ]);

        $learner = $this->learner()->train($training, self::BASE);

        $this->assertTrue($learner['active'], (string) $learner['reason']);
        $this->assertLessThan($learner['base_mae'] * 0.97, $learner['learned_mae']);
        $payday = collect($learner['factors'])->firstWhere('factor', 'near_payday');
        $this->assertNotNull($payday);
        $this->assertGreaterThan(10, $payday['effect_pct']);
        $this->assertGreaterThan(0, $learner['rounds']);

        // Applied to coming dates: a payday Saturday is lifted, a regular one is not
        $payDay = $this->learner()->correction($learner, ForecastLearner::features(6, true, null, null));
        $regular = $this->learner()->correction($learner, ForecastLearner::features(6, false, null, null));
        $this->assertGreaterThan($regular * 1.1, $payDay);
    }

    public function test_it_learns_that_rainy_evenings_sell_less(): void
    {
        mt_srand(11);
        $training = $this->history(24, fn ($i, $wd) => [
            round(10000 * ($i % 4 === 1 ? 0.75 : 1.0) * (1 + mt_rand(-30, 30) / 1000), 2), false, $i % 4 === 1 ? 8.0 : 0.0,
        ]);

        $learner = $this->learner()->train($training, self::BASE);

        $this->assertTrue($learner['active'], (string) $learner['reason']);
        $rain = collect($learner['factors'])->firstWhere('factor', 'rain');
        $this->assertNotNull($rain);
        $this->assertLessThan(-8, $rain['effect_pct']);
        // Without a weather forecast (rain unknown) the rain weight plays no part
        $this->assertNotContains('rain', ForecastLearner::features(5, false, null, null));
    }

    public function test_it_stays_off_when_misses_are_just_noise(): void
    {
        mt_srand(3);
        $training = $this->history(24, fn ($i, $wd) => [round(10000 * (1 + mt_rand(-150, 150) / 1000), 2), intdiv($i, 3) % 2 === 0, null]);

        $learner = $this->learner()->train($training, self::BASE);

        $this->assertFalse($learner['active']);
        $this->assertNotNull($learner['reason']);
        $this->assertSame(1.0, $this->learner()->correction($learner, ['wd:5', 'near_payday']));
    }

    public function test_it_needs_enough_history(): void
    {
        $training = $this->history(5, fn ($i, $wd) => [10000.0, false, null]);

        $learner = $this->learner()->train($training, self::BASE);

        $this->assertFalse($learner['active']);
        $this->assertStringContainsString('Needs', $learner['reason']);
    }

    public function test_it_stops_retrying_once_the_target_is_reached(): void
    {
        mt_srand(7);
        $level = [5 => 9000, 6 => 12000, 7 => 10000];
        $payWeek = fn ($i) => intdiv($i, 3) % 2 === 0;
        $training = $this->history(24, fn ($i, $wd) => [
            round($level[$wd] * ($payWeek($i) ? 1.3 : 1.0) * (1 + mt_rand(-20, 20) / 1000), 2), $payWeek($i), null,
        ]);

        $learner = $this->learner()->train($training, self::BASE, 0.9);

        // The simple setup already gets there, so no more complex one is tried
        $this->assertCount(1, $learner['attempts']);
        $this->assertSame('basic', $learner['setup']);
        $this->assertGreaterThanOrEqual(90, $learner['search_accuracy']);
        $this->assertTrue($learner['target_met']);
        $this->assertGreaterThanOrEqual(90, $learner['accuracy']);
        $this->assertGreaterThan($learner['base_accuracy'], $learner['learned_accuracy']);
    }

    public function test_it_retries_with_factor_pairs_when_the_simple_setup_falls_short(): void
    {
        mt_srand(5);
        // Payday lifts only Saturdays (+80%); a single payday weight cannot fit Fri, Sat and Sun at once
        $payWeek = fn ($i) => intdiv($i, 3) % 2 === 0;
        $training = $this->history(30, fn ($i, $wd) => [
            round(10000 * ($payWeek($i) && $wd === 6 ? 1.8 : 1.0) * (1 + mt_rand(-20, 20) / 1000), 2), $payWeek($i), null,
        ]);

        $learner = $this->learner()->train($training, self::BASE, 0.9);

        $this->assertGreaterThan(1, count($learner['attempts']));
        $this->assertSame('basic', $learner['attempts'][0]['name']);
        $this->assertLessThan(90, $learner['attempts'][0]['accuracy']);
        $this->assertSame('paired', $learner['feature_set']);
        $this->assertTrue($learner['active'], (string) $learner['reason']);
        $this->assertGreaterThanOrEqual(90, $learner['search_accuracy']);
        $this->assertNotNull(collect($learner['factors'])->firstWhere('factor', 'wd:6+payday'));

        // Coming dates use the same factor pairs
        $features = ForecastLearner::features(6, true, null, null, $learner['feature_set']);
        $this->assertContains('wd:6+payday', $features);
        $sat = $this->learner()->correction($learner, $features);
        $fri = $this->learner()->correction($learner, ForecastLearner::features(5, true, null, null, $learner['feature_set']));
        $this->assertGreaterThan($fri * 1.2, $sat);
    }

    public function test_it_gives_up_honestly_when_noise_keeps_it_below_the_target(): void
    {
        mt_srand(3);
        $training = $this->history(24, fn ($i, $wd) => [round(10000 * (1 + mt_rand(-250, 250) / 1000), 2), false, null]);

        $learner = $this->learner()->train($training, self::BASE, 0.9);

        // Every setup was tried, none reached 90%, and it says so rather than claiming it
        $this->assertCount(4, $learner['attempts']);
        $this->assertFalse($learner['target_met']);
        $this->assertLessThan(90, $learner['accuracy']);
    }

    public function test_the_correction_is_bounded(): void
    {
        $learner = ['active' => true, 'weights' => ['base' => 2.0, 'wd:5' => 2.0]];
        $this->assertSame(ForecastLearner::MAX_FACTOR, $this->learner()->correction($learner, ['wd:5']));
        $learner['weights'] = ['base' => -2.0];
        $this->assertSame(ForecastLearner::MIN_FACTOR, $this->learner()->correction($learner, ['wd:6']));
    }
}
