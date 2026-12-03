<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BakesDailySalesTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = '/api/v1/bakes/daily-sales';

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-30 00:30', 'Asia/Manila'));
        $this->token = str_repeat('a', 64);
        config(['bakes.daily_sales_token_sha256' => hash('sha256', $this->token)]);
    }

    public function test_only_the_dedicated_token_is_accepted_and_it_is_disabled_without_config(): void
    {
        $this->getJson(self::PATH)->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Bearer');
        $this->actingAs(User::factory()->create())->getJson(self::PATH)->assertUnauthorized();
        $this->withToken(str_repeat('b', 64))->getJson(self::PATH)->assertUnauthorized();
        $this->withToken($this->token)->getJson(self::PATH.'?from=2026-11-27&to=2026-11-29')->assertOk();
        config(['bakes.daily_sales_token_sha256' => null]);
        $this->getJson(self::PATH)->assertUnauthorized();
    }

    public function test_it_returns_only_net_payment_totals_in_manila_date_order(): void
    {
        $user = User::factory()->create();
        foreach ([
            ['payment', 8, '2026-11-26 23:59:59'],
            ['payment', 140.75, '2026-11-29 23:59:59'],
            ['payment', 100.50, '2026-11-27 00:00:00'],
            ['payment', -20.25, '2026-11-27 14:00:00'],
            ['order', 450, '2026-11-27 14:00:00'],
            ['expense', 50, '2026-11-28 14:00:00'],
            ['payment', 900, '2026-11-30 00:00:00'],
        ] as [$type, $amount, $at]) {
            DB::table('financial_transactions')->insert([
                'user_id' => $user->id,
                'type' => $type,
                'amount' => $amount,
                'transacted_at' => $at,
                'description' => 'Private ledger text',
            ]);
        }

        $response = $this->withToken($this->token)->getJson(self::PATH.'?from=2026-11-27&to=2026-11-29');
        $response->assertOk()->assertExactJson([
            'from' => '2026-11-27',
            'to' => '2026-11-29',
            'timezone' => 'Asia/Manila',
            'currency' => 'PHP',
            'days' => [
                ['date' => '2026-11-27', 'net_sales_centavos' => 8025, 'positive_payments' => 1],
                ['date' => '2026-11-29', 'net_sales_centavos' => 14075, 'positive_payments' => 1],
            ],
        ]);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_invalid_ranges_are_rejected_and_the_limit_is_inclusive(): void
    {
        $this->withToken($this->token);
        foreach ([
            '',
            '?from=2026-11-31&to=2026-11-29',
            '?from=2026-11-29&to=2026-11-27',
            '?from=2026-11-29&to=2026-11-30',
            '?from=2025-11-28&to=2026-11-29',
        ] as $query) {
            $this->getJson(self::PATH.$query)->assertUnprocessable();
        }
        $this->getJson(self::PATH.'?from=2025-11-29&to=2026-11-29')->assertOk()->assertJsonPath('days', []);
    }

    public function test_the_credential_cannot_write_or_open_other_reports(): void
    {
        $this->withToken($this->token)
            ->postJson(self::PATH)->assertMethodNotAllowed();
        $this->getJson('/api/v1/reports/daily-sales')->assertUnauthorized();
    }

    public function test_requests_are_rate_limited(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->getJson(self::PATH)->assertUnauthorized();
        }

        $this->getJson(self::PATH)->assertTooManyRequests();
    }
}
