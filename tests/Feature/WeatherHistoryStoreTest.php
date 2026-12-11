<?php

namespace Tests\Feature;

use App\Models\FinancialTransaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WeatherHistoryStoreTest extends TestCase
{
    use RefreshDatabase;

    public function test_observed_weather_is_fetched_in_one_go_and_survives_clearing_the_cache(): void
    {
        // The real store: a database table of its own (tests default it to the array driver)
        config(['cache.stores.weather.driver' => 'database']);
        Cache::forgetDriver('weather');
        $this->travelTo(CarbonImmutable::parse('2026-11-28 10:00', 'Asia/Manila'));
        $user = User::factory()->create();
        $fridays = [];
        for ($day = CarbonImmutable::parse('2026-08-07'); $day->toDateString() < '2026-11-28'; $day = $day->addWeek()) {
            $fridays[] = $day->toDateString();
            FinancialTransaction::create(['user_id' => $user->id, 'type' => 'payment', 'amount' => 15000,
                'description' => 'Sales', 'transacted_at' => $day->toDateString().' 18:00:00']);
        }
        $this->assertGreaterThan(12, count($fridays));
        Http::fake(['weather.visualcrossing.com/*' => function (Request $request) {
            $date = basename(parse_url($request->url(), PHP_URL_PATH));

            return Http::response(['days' => [['hours' => array_map(fn ($hour) => [
                'datetimeEpoch' => CarbonImmutable::parse($date, 'Asia/Manila')->startOfDay()->addHours($hour)->timestamp,
                'precip' => 1, 'source' => 'obs', 'conditions' => 'Rain',
            ], range(0, 23))]]]);
        }]);

        // Every missing date at once, not 12 at a time
        $this->artisan('forecast:backfill-weather', ['--all' => true])
            ->expectsOutput(count($fridays).' of '.count($fridays).' service dates have observed weather.')->assertSuccessful();
        Http::assertSentCount(count($fridays));
        $this->assertSame(count($fridays), DB::table('weather_cache')->count());

        // Clearing the app cache (optimize:clear runs cache:clear) leaves the weather history alone
        $this->artisan('cache:clear')->assertSuccessful();
        $this->assertSame(count($fridays), DB::table('weather_cache')->count());
        $this->artisan('forecast:backfill-weather', ['--all' => true])->assertSuccessful();
        Http::assertSentCount(count($fridays));
    }
}
