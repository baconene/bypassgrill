<?php

namespace Tests\Feature;

use App\Models\FinancialTransaction;
use App\Models\ForecastSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ForecastSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_persist_bounded_thresholds_without_changing_live_snapshots(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('admin'));
        $this->actingAs($admin);
        $this->assertSame(ForecastSetting::DEFAULTS, ForecastSetting::policy());
        $this->row('2026-12-04', 8000, 'live', 0.8);
        $this->patch('/settings/predictions', ['rain_cap_pct' => 0] + ForecastSetting::DEFAULTS)->assertRedirect();
        $this->assertSame(0, ForecastSetting::policy()['rain_cap_pct']);
        $this->assertDatabaseHas('production_forecast_snapshots', ['estimated_net_sales' => 8000, 'rain_factor' => 0.8]);
        $this->patchJson('/settings/predictions', ['rain_cap_pct' => 41] + ForecastSetting::DEFAULTS)->assertUnprocessable();
        $this->actingAs(User::factory()->create())->patchJson('/settings/predictions', ForecastSetting::DEFAULTS)->assertForbidden();
    }

    public function test_comparison_preserves_temporal_split_and_replays_saved_live_rain(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 19)->startOfDay());
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('admin'));
        $this->actingAs($admin);
        $this->row('2026-10-31', 9000, 'replay', null, 9500);
        $this->row('2026-11-28', 9000, 'replay', null, 10000);
        $this->row('2026-12-04', 8000, 'live', 0.8);
        $this->row('2026-12-18', 8000, 'live', 0.8);
        $this->row('2026-12-17', 8000, 'live', 0.8, capturedHour: '18:00:00');
        foreach (['2026-12-04' => 9600, '2026-12-18' => 10500, '2026-12-17' => 10000] as $day => $amount) {
            FinancialTransaction::create([
                'type' => 'payment', 'amount' => $amount, 'description' => 'Paid sales', 'user_id' => $admin->id,
                'transacted_at' => $day.' 20:00:00',
            ]);
        }
        $this->postJson('/settings/predictions/compare', ['rain_cap_pct' => 0] + ForecastSetting::DEFAULTS)
            ->assertOk()
            ->assertJsonPath('groups.replay_train.saved.mae', 500)
            ->assertJsonPath('groups.replay_holdout.saved.mae', 1000)
            ->assertJsonPath('groups.live_early.saved.mae', 1600)
            ->assertJsonPath('groups.live_early.candidate.mae', 400)
            ->assertJsonPath('groups.live_later.saved.n', 1)
            ->assertJsonPath('groups.live_later.saved.mae', 2500)
            ->assertJsonPath('groups.live_later.candidate.mae', 500)
            ->assertJsonPath('affected_live_dates', 2);
        $this->assertDatabaseCount('forecast_settings', 0);
        $this->assertDatabaseCount('production_forecast_snapshots', 5);
    }

    private function row(string $date, int $estimate, string $type, ?float $rain, ?int $actual = null, string $capturedHour = '10:00:00'): void
    {
        DB::table('production_forecast_snapshots')->insert([
            'forecast_as_of' => $date, 'service_date' => $date, 'captured_at' => "$date $capturedHour",
            'estimated_net_sales' => $estimate, 'model_version' => 'test', 'used_context' => false,
            'sample_days' => 10, 'payday_distance' => 3, 'weather_source' => $rain ? 'forecast' : 'history',
            'tolerance_pct' => 10, 'run_type' => $type, 'rain_factor' => $rain, 'forecast_rainy_hours' => $rain ? 6 : null,
            'actual_net_sales' => $actual, 'result' => $actual ? 'hit' : 'pending',
        ]);
    }
}
