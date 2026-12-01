<?php

namespace Tests\Feature;

use App\Services\HolidayCalendar;
use App\Services\ProductionDemandModel;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ThirteenthMonthFactorTest extends TestCase
{
    use RefreshDatabase;

    private function special(string $date): ?string
    {
        return app(HolidayCalendar::class)->specialDay(CarbonImmutable::parse($date, 'Asia/Manila'));
    }

    public function test_december_bonus_window_is_flagged_and_can_be_turned_off(): void
    {
        config(['services.forecast.thirteenth_month' => ['uplift' => 1.2, 'start' => '12-13', 'end' => '12-31']]);
        $this->assertSame('thirteenth_month', $this->special('2026-12-13'));
        $this->assertSame('thirteenth_month', $this->special('2026-12-25')); // outranks the Christmas long weekend
        $this->assertSame('thirteenth_month', $this->special('2026-12-31'));
        // Early December, before the window, is untouched
        $this->assertNotSame('thirteenth_month', $this->special('2026-12-05'));

        config(['services.forecast.thirteenth_month' => ['uplift' => 1.0, 'start' => '12-13', 'end' => '12-31']]);
        $this->assertNotSame('thirteenth_month', $this->special('2026-12-25'), 'uplift 1.0 turns the factor off');
    }

    public function test_starting_uplift_is_used_until_there_is_december_history_then_it_is_learned(): void
    {
        $model = app(ProductionDemandModel::class);

        // A steady ₱15,000 store with no December dates at all: the starting uplift stands in
        $history = [];
        for ($week = 0; $week < 12; $week++) {
            foreach ([5, 6, 7] as $weekday) {
                $date = CarbonImmutable::parse('2026-09-04')->addWeeks($week)->addDays($weekday - 5)->toDateString();
                $history[$date] = ['date' => $date, 'weekday' => $weekday, 'net_sales' => 15000 + ($week % 2 ? 200 : -200), 'special' => null];
            }
        }
        $start = $model->seasonalUplift($history, 'thirteenth_month', 1.2);
        $this->assertSame(['factor' => 1.2, 'days' => 0, 'source' => 'starting'], $start);

        // Add past December dates that actually sold ~30% above the trend: now it learns, ignoring the start value
        $i = 0;
        for ($d = CarbonImmutable::parse('2026-12-13'); $d->lte('2026-12-28'); $d = $d->addDay()) {
            if ($d->dayOfWeekIso >= 5) {
                $history = [$d->toDateString() => ['date' => $d->toDateString(), 'weekday' => $d->dayOfWeekIso, 'net_sales' => 19500, 'special' => 'thirteenth_month']] + $history;
                $i++;
            }
        }
        // December 2026 sits after the Sep–Nov history, so each learned date has 6+ prior days
        ksort($history);
        $learned = $model->seasonalUplift($history, 'thirteenth_month', 1.2);
        $this->assertSame('learned', $learned['source']);
        $this->assertGreaterThanOrEqual(3, $learned['days']);
        $this->assertGreaterThan(1.0, $learned['factor']);
    }
}
