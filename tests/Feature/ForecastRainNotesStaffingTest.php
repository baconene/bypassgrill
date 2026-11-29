<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\FinancialTransaction;
use App\Models\PayrollRecord;
use App\Models\User;
use App\Services\ForecastSnapshots;
use App\Services\HrisStaffing;
use App\Services\ProductionDemandModel;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ForecastRainNotesStaffingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    /** Fri–Sun from Sep 4 to Nov 22; every fourth date rained all evening and sold ₱10,000 instead of ₱15,000. */
    private array $wet = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create();
        $this->admin->assignRole(Role::findOrCreate('admin', 'web'));
        $this->actingAs($this->admin);
        $this->travelTo(CarbonImmutable::parse('2026-11-27 10:00', 'Asia/Manila'));
    }

    private function history(): void
    {
        $i = 0;
        for ($friday = CarbonImmutable::parse('2026-09-04'); $friday->lt('2026-11-27'); $friday = $friday->addWeek()) {
            foreach ([0, 1, 2] as $offset) {
                $date = $friday->addDays($offset)->toDateString();
                $wet = $i++ % 4 === 1;
                if ($wet) {
                    $this->wet[] = $date;
                }
                FinancialTransaction::create(['user_id' => $this->admin->id, 'type' => 'payment', 'amount' => $wet ? 10000 : 15000,
                    'description' => 'Fixture', 'transacted_at' => $date.' 17:00:00']);
            }
        }
    }

    /** Observed rain all evening on the wet dates; the forecast gives every service hour an 80% chance of rain. */
    private function weather(): void
    {
        $wet = $this->wet;
        Http::fake(['weather.visualcrossing.com/*' => function (Request $request) use ($wet) {
            $last = basename(parse_url($request->url(), PHP_URL_PATH));
            $forecast = str_contains($last, ',');
            $today = CarbonImmutable::now('Asia/Manila');
            $days = $forecast ? [$today->toDateString(), $today->addDay()->toDateString(), $today->addDays(2)->toDateString()] : [$last];

            return Http::response(['days' => array_map(fn ($date) => ['hours' => array_map(fn ($hour) => [
                'datetimeEpoch' => CarbonImmutable::parse($date, 'Asia/Manila')->startOfDay()->addHours($hour)->timestamp,
                'precip' => in_array($date, $wet, true) ? 1.5 : 0,
                'precipprob' => $forecast ? 80 : 0,
                'source' => $forecast ? 'fcst' : 'obs',
                'conditions' => 'Rain',
            ], range(15, 21))], $days)]);
        }]);
    }

    public function test_rain_factor_is_learned_from_nights_that_rained_through_service(): void
    {
        $days = [];
        $i = 0;
        for ($friday = CarbonImmutable::parse('2026-07-03'); $friday->lt('2026-11-27'); $friday = $friday->addWeek()) {
            foreach ([5, 6, 7] as $weekday) {
                $date = $friday->addDays($weekday - 5)->toDateString();
                $wet = $i % 4 === 1;
                $days[$date] = ['date' => $date, 'weekday' => $weekday, 'net_sales' => $wet ? 11000 : 15000, 'rainy_hours' => [$wet ? 7 : 1, null][$i++ % 10 === 9 ? 1 : 0]];
            }
        }

        $rain = app(ProductionDemandModel::class)->rainFactor($days);
        $this->assertGreaterThan(10, $rain['days']);
        $this->assertEqualsWithDelta(0.78, $rain['factor'], 0.06);
        $this->assertSame(['factor' => 1.0, 'days' => 0], app(ProductionDemandModel::class)->rainFactor(array_map(fn ($d) => ['rainy_hours' => null] + $d, $days)));
    }

    public function test_forecast_lowers_sales_and_prep_when_rain_is_expected_all_evening_and_saves_it(): void
    {
        $this->history();
        $this->weather();
        // The first request loads observed weather in batches; repeat until all of it is in
        for ($i = 0; $i < 4; $i++) {
            $response = $this->getJson('/api/v1/reports/production-forecast')->assertOk();
            if ($response->json('model.weather_days') === $response->json('model.training_days')) {
                break;
            }
        }

        $rain = $response->json('model.rain');
        $this->assertGreaterThanOrEqual(3, $rain['days']);
        $this->assertLessThan(0.95, $rain['factor']); // about 0.67 observed, shrunk while examples are few
        $friday = $response->json('days.0');
        $this->assertSame(7, $friday['forecast_rainy_hours']);
        $this->assertEquals($rain['factor'], $friday['rain_factor']);
        // Later dates outside the hourly forecast keep the plain estimate
        $this->assertNull($response->json('month.3.rain_factor'));

        app(ForecastSnapshots::class)->capture(CarbonImmutable::now('Asia/Manila'));
        $saved = DB::table('production_forecast_snapshots')->where('service_date', '2026-11-27')->first();
        $this->assertSame(7, (int) $saved->forecast_rainy_hours);
        $this->assertEquals($rain['factor'], (float) $saved->rain_factor);
    }

    public function test_noted_unusual_nights_leave_training_and_show_in_the_report(): void
    {
        $this->history();
        $this->weather();
        $before = $this->getJson('/api/v1/reports/production-forecast')->json('model.training_days');

        $this->postJson('/api/v1/service-day-notes', ['date' => '2026-11-20', 'tags' => ['closed_early', 'short_staffed'], 'note' => 'Generator broke'])
            ->assertOk()->assertJsonPath('note.unusual', true);
        $this->postJson('/api/v1/service-day-notes', ['date' => '2026-11-21', 'tags' => ['nothing_unusual']])
            ->assertOk()->assertJsonPath('note.unusual', false);
        $this->postJson('/api/v1/service-day-notes', ['date' => '2026-11-28', 'tags' => ['closed_early']])->assertUnprocessable();

        $this->assertSame($before - 1, app(\App\Services\OperatingInsights::class)->forecast(CarbonImmutable::now('Asia/Manila'))['model']['training_days']);
        $features = app(\App\Services\ServiceDayFeatures::class)->forDates(['2026-11-20'], CarbonImmutable::now('Asia/Manila'));
        $this->assertSame('Closed early; Short-staffed; Generator broke', $features['2026-11-20']['day_note']);
    }

    public function test_staffing_comes_from_hris_days_worked_unless_entered_for_the_date(): void
    {
        // Two-week period Nov 16–29 with 4 service dates (Fri–Sun Nov 20–22 and Fri Nov 27)
        foreach (['2026-11-20', '2026-11-21', '2026-11-22', '2026-11-27'] as $date) {
            FinancialTransaction::create(['user_id' => $this->admin->id, 'type' => 'payment', 'amount' => 9000, 'description' => 'Sale', 'transacted_at' => $date.' 18:00:00']);
        }
        $pay = function (string $name, float $days) {
            $employee = Employee::create(['name' => $name, 'position' => 'Crew', 'base_rate' => 500, 'is_active' => true, 'hired_at' => '2026-01-01']);
            PayrollRecord::create(['employee_id' => $employee->id, 'period_start' => '2026-11-16', 'period_end' => '2026-11-29',
                'days_worked' => $days, 'gross_pay' => 0, 'deductions' => 0, 'net_pay' => 0, 'status' => 'paid']);
        };
        $pay('Ana', 4);   // every service date
        $pay('Ben', 2);   // half of them
        $pay('Cel', 6);   // more days than service dates (prep days): counts as one person
        DB::table('deposit_controls')->insert(['user_id' => $this->admin->id, 'opening_snapshot' => '{}',
            'opened_at' => '2026-11-21 15:00:00', 'closed_at' => '2026-11-21 23:00:00', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('service_day_staffing')->insert(['service_date' => '2026-11-22', 'headcount' => 4, 'staff_hours' => 30, 'created_at' => now(), 'updated_at' => now()]);

        $staff = app(HrisStaffing::class)->forDates(['2026-11-20', '2026-11-21', '2026-11-22', '2026-11-13']);

        $this->assertSame(['headcount' => 2.5, 'staff_hours' => 17.5, 'employees' => 3, 'source' => 'hris'], $staff['2026-11-20']); // 7-hour default shift
        $this->assertEquals(20.0, $staff['2026-11-21']['staff_hours']); // the shift ran 8 hours
        $this->assertSame('manual', $staff['2026-11-22']['source']);
        $this->assertEquals(30.0, $staff['2026-11-22']['staff_hours']);
        $this->assertArrayNotHasKey('2026-11-13', $staff, 'No payroll covers it');
    }
}
