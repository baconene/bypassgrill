<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\HeatmapSalesPace;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class HeatmapSalesPaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_pace_uses_saved_morning_forecast_and_only_receipts_available_before_cutoff(): void
    {
        $today = CarbonImmutable::parse('2026-12-18 19:30:00', 'Asia/Manila');
        $user = User::factory()->create();
        DB::table('production_forecast_snapshots')->insert([
            'run_type' => 'live', 'forecast_as_of' => '2026-12-18', 'service_date' => '2026-12-18',
            'captured_at' => '2026-12-18 10:00:00', 'estimated_net_sales' => 10000, 'model_version' => 'test',
            'sample_days' => 18, 'payday_distance' => 1, 'weather_source' => 'forecast',
            'used_context' => false, 'tolerance_pct' => 10,
        ]);
        for ($i = 1; $i <= 5; $i++) {
            $date = $today->subWeeks($i)->toDateString();
            $this->receipt($user, "$date 18:15:00", "$date 18:15:00", 4000);
            $this->receipt($user, "$date 20:15:00", "$date 20:15:00", 4000);
            // This cannot leak into the prior sample if it was recorded after the forecast date.
            $this->receipt($user, "$date 18:30:00", '2026-12-19 00:15:00', 20000);
        }
        $this->receipt($user, '2026-12-18 18:15:00', '2026-12-18 18:15:00', 6000);
        $this->receipt($user, '2026-12-18 18:40:00', '2026-12-18 19:10:00', 5000);
        $this->receipt($user, '2026-12-18 19:00:00', '2026-12-18 19:00:00', 6000);

        $pace = app(HeatmapSalesPace::class);
        $this->assertNull($pace->latest($today->setTime(18, 59)));
        $point = $pace->latest($today);
        $this->assertSame('2026-12-18', $point['service_date']);
        $this->assertEquals(6000, $point['paid_at_cutoff']);
        $this->assertEquals(50, $point['typical_share_pct']);
        $this->assertEquals(10500, $point['closing_estimate']);
        $this->assertSame(5, $point['sample_days']);
        $eight = $pace->latest($today->setTime(20, 0));
        $this->assertSame(20, $eight['cutoff_hour']);
        $this->assertEquals(17000, $eight['paid_at_cutoff']);
        $this->assertEquals(28000, $eight['closing_estimate']);
        $nine = $pace->latest($today->setTime(21, 0));
        $this->assertSame(21, $nine['cutoff_hour']);
        $this->assertEquals(0, $nine['typical_remaining']);
        $this->assertEquals(17000, $nine['closing_estimate']);
        $this->assertSame($nine, $pace->latest($today->addDay()->setTime(8, 0)));
        $this->assertDatabaseCount('production_forecast_snapshots', 1);
        DB::table('production_forecast_snapshots')->update(['captured_at' => '2026-12-18 18:05:00']);
        $this->assertNull($pace->latest($today));
    }

    private function receipt(User $user, string $paid, string $recorded, int $amount): void
    {
        DB::table('financial_transactions')->insert([
            'type' => 'payment', 'description' => 'Test paid sales', 'amount' => $amount,
            'transacted_at' => $paid, 'created_at' => $recorded, 'user_id' => $user->id,
        ]);
    }
}
