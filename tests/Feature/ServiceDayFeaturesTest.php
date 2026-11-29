<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use App\Services\ServiceDayFeatures;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ServiceDayFeaturesTest extends TestCase
{
    use RefreshDatabase;

    private function order(User $user, string $at, float $total, string $type = 'dine_in', string $payment = 'paid', string $status = 'completed'): void
    {
        $order = new Order(['user_id' => $user->id, 'status' => $status, 'payment_status' => $payment, 'order_type' => $type, 'total_amount' => $total]);
        $order->created_at = $at;
        $order->save();
    }

    public function test_each_service_date_gets_hours_orders_staffing_bookings_promos_and_stalls(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-29 10:00', 'Asia/Manila'));
        $user = User::factory()->create();
        $now = now();

        // Nov 20: shift 15:00–19:30 (closed early), three paid orders, one unpaid and one cancelled left out
        DB::table('deposit_controls')->insert([
            'user_id' => $user->id, 'opening_snapshot' => '{}', 'opened_at' => '2026-11-20 15:00:00', 'closed_at' => '2026-11-20 19:30:00', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->order($user, '2026-11-20 16:10:00', 500);
        $this->order($user, '2026-11-20 17:45:00', 300, 'takeout');
        $this->order($user, '2026-11-20 19:05:00', 1200, 'delivery');
        $this->order($user, '2026-11-20 19:20:00', 999, payment: 'pending');
        $this->order($user, '2026-11-20 19:25:00', 999, status: 'cancelled');
        DB::table('service_day_staffing')->insert(['service_date' => '2026-11-20', 'headcount' => 2, 'staff_hours' => 10, 'created_at' => $now, 'updated_at' => $now]);

        // Nov 21: a booking for 12, another cancelled; a promo through the 21st; one stall rented across both days
        DB::table('reservations')->insert([
            ['contact_name' => 'Cruz', 'reserved_at' => '2026-11-21 18:00:00', 'party_size' => 12, 'status' => 'confirmed', 'created_at' => $now, 'updated_at' => $now],
            ['contact_name' => 'Reyes', 'reserved_at' => '2026-11-21 19:00:00', 'party_size' => 6, 'status' => 'cancelled', 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('advertisements')->insert(['type' => 'promo', 'title' => 'Bucket deal', 'starts_at' => '2026-11-21 00:00:00', 'ends_at' => '2026-11-21 23:59:00', 'created_at' => $now, 'updated_at' => $now]);
        $stall = DB::table('rental_stalls')->value('id') ?? DB::table('rental_stalls')->insertGetId(['number' => 1, 'label' => 'Stall 1', 'created_at' => $now, 'updated_at' => $now]);
        $tenant = DB::table('rental_tenants')->insertGetId(['name' => 'Ana', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('rental_schedules')->insert(['stall_id' => $stall, 'tenant_id' => $tenant, 'status' => 'confirmed', 'start_date' => '2026-11-20', 'end_date' => '2026-11-21', 'price' => 500, 'created_at' => $now, 'updated_at' => $now]);

        $features = app(ServiceDayFeatures::class)->forDates(['2026-11-20', '2026-11-21'], CarbonImmutable::now('Asia/Manila'));

        $friday = $features['2026-11-20'];
        $this->assertSame(['15:00', '19:30', 4.5], [$friday['shift_opened'], $friday['shift_closed'], $friday['shift_hours']]);
        $this->assertSame(['16:10', '19:05', 3], [$friday['first_order'], $friday['last_order'], $friday['paid_orders']]);
        $this->assertEquals(666.67, $friday['average_order']);
        $this->assertEquals(40.0, $friday['sales_by_6pm_pct']);
        $this->assertEquals([33.3, 33.3, 33.3], [$friday['dine_in_pct'], $friday['takeout_pct'], $friday['delivery_pct']]);
        $this->assertSame([2.0, 10.0, 200.0, 'manual'], [$friday['staff_headcount'], $friday['staff_hours'], $friday['sales_per_staff_hour'], $friday['staff_source']]);
        $this->assertSame([0, 0, 1], [$friday['reservations'], $friday['promo_running'], $friday['stalls_rented']]);

        $saturday = $features['2026-11-21'];
        $this->assertSame([1, 12, 1, 1], [$saturday['reservations'], $saturday['reserved_guests'], $saturday['promo_running'], $saturday['stalls_rented']]);
        $this->assertSame([0, null, null], [$saturday['paid_orders'], $saturday['average_order'], $saturday['shift_hours']]);
        $this->assertSame(array_keys($friday), ServiceDayFeatures::COLUMNS);
    }
}
