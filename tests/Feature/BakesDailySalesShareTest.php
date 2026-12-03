<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class BakesDailySalesShareTest extends TestCase
{
    use RefreshDatabase;

    private const CREATE_PATH = '/reports/daily-sales/share';

    private const PUBLIC_PATH = '/api/v1/bakes/shared-daily-sales';

    private const RANGE = ['from' => '2026-11-27', 'to' => '2026-11-29'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-30 00:30', 'Asia/Manila'));
    }

    public function test_only_an_authenticated_admin_can_create_a_share_link(): void
    {
        $this->postJson(self::CREATE_PATH, self::RANGE)->assertUnauthorized();

        $reader = User::factory()->create();
        $reader->givePermissionTo(Permission::findOrCreate('view reports'));
        $this->actingAs($reader)->postJson(self::CREATE_PATH, self::RANGE)->assertForbidden();

        $admin = $this->admin();
        $this->actingAs($admin)->postJson(self::CREATE_PATH, ['from' => '2026-11-27', 'to' => '2026-11-30'])
            ->assertUnprocessable();
    }

    public function test_the_signed_url_exposes_only_aggregate_sales_for_its_fixed_range_without_a_session(): void
    {
        $admin = $this->admin();
        foreach ([
            ['payment', 9, '2026-11-26 23:59:59'],
            ['payment', 100.50, '2026-11-27 00:00:00'],
            ['payment', -20.25, '2026-11-27 14:00:00'],
            ['expense', 60, '2026-11-28 14:00:00'],
            ['payment', 140.75, '2026-11-29 23:59:59'],
            ['payment', 900, '2026-11-30 00:00:00'],
        ] as [$type, $amount, $at]) {
            DB::table('financial_transactions')->insert([
                'user_id' => $admin->id,
                'type' => $type,
                'amount' => $amount,
                'transacted_at' => $at,
                'description' => 'Never share ledger descriptions',
            ]);
        }

        $result = $this->actingAs($admin)->postJson(self::CREATE_PATH, self::RANGE)
            ->assertCreated()->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('no-store', $result->headers->get('Cache-Control'));
        $this->assertSame(now()->addHour()->toIso8601String(), $result->json('expires_at'));
        $path = $this->relative($result->json('url'));
        $this->app['auth']->forgetGuards();

        $response = $this->getJson($path)->assertOk()
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertExactJson(self::RANGE + [
                'timezone' => 'Asia/Manila',
                'currency' => 'PHP',
                'days' => [
                    ['date' => '2026-11-27', 'net_sales_centavos' => 8025, 'positive_payments' => 1],
                    ['date' => '2026-11-29', 'net_sales_centavos' => 14075, 'positive_payments' => 1],
                ],
            ]);
        $this->assertGuest();
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->postJson($path)->assertMethodNotAllowed();
        $this->getJson('/api/v1/bakes/daily-sales?from=2026-11-27&to=2026-11-29')->assertUnauthorized();
    }

    public function test_unsigned_tampered_nonexpiring_and_expired_urls_return_not_found(): void
    {
        $result = $this->actingAs($this->admin())->postJson(self::CREATE_PATH, self::RANGE)->assertCreated();
        $path = $this->relative($result->json('url'));
        $this->app['auth']->forgetGuards();
        $nonExpiring = URL::signedRoute('api.bakes.shared-daily-sales', self::RANGE, absolute: false);

        $this->getJson(self::PUBLIC_PATH.'?from=2026-11-27&to=2026-11-29')->assertNotFound();
        $this->getJson(str_replace('from=2026-11-27', 'from=2026-11-01', $path))->assertNotFound();
        $this->getJson($path.'&to=2026-11-30')->assertNotFound();
        $this->getJson($nonExpiring)->assertNotFound();

        $this->travel(61)->minutes();
        $this->getJson($path)->assertNotFound()->assertHeader('Referrer-Policy', 'no-referrer');
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('admin'));

        return $admin;
    }

    private function relative(string $url): string
    {
        return parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);
    }
}
