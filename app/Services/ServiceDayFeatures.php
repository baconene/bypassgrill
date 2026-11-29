<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Facts about how each service date actually ran, gathered from data the store already records, for the
 * predictions export. They are candidates to explain forecast misses (short hours, short staff, a big booking,
 * a promo, a busy food park, rain during service) before any of them is used by the forecast itself.
 */
class ServiceDayFeatures
{
    /** Sales up to this hour show how a night is going early enough to adjust prep */
    public const EARLY_HOUR = 18;

    public const COLUMNS = [
        'shift_opened', 'shift_closed', 'shift_hours', 'first_order', 'last_order', 'paid_orders', 'average_order',
        'sales_by_6pm_pct', 'dine_in_pct', 'takeout_pct', 'delivery_pct', 'staff_headcount', 'staff_hours',
        'sales_per_staff_hour', 'staff_source', 'reservations', 'reserved_guests', 'promo_running', 'stalls_rented',
        'rainy_service_hours', 'sold_out_products', 'day_note',
    ];

    public function __construct(
        private StoreWeather $weather,
        private StockSignals $stock,
        private HrisStaffing $staffing,
        private ServiceDayNotes $notes,
    ) {}

    /**
     * @param  list<string>  $dates  service dates (Y-m-d)
     * @return array<string, array<string, string|int|float|null>> date => column => value
     */
    public function forDates(array $dates, CarbonImmutable $now): array
    {
        if ($dates === []) {
            return [];
        }
        sort($dates);
        $from = CarbonImmutable::parse($dates[0], StoreWeather::TIMEZONE)->startOfDay();
        $until = CarbonImmutable::parse(end($dates), StoreWeather::TIMEZONE)->addDay()->startOfDay();
        $wanted = array_flip($dates);
        $day = fn ($timestamp) => substr((string) $timestamp, 0, 10);
        $clock = fn ($timestamp) => $timestamp === null ? null : substr((string) $timestamp, 11, 5);

        $shifts = [];
        foreach (DB::table('deposit_controls')->where('opened_at', '>=', $from)->where('opened_at', '<', $until)
            ->get(['opened_at', 'closed_at']) as $shift) {
            $date = $day($shift->opened_at);
            $shifts[$date]['opened'] = min($shifts[$date]['opened'] ?? $shift->opened_at, $shift->opened_at);
            if ($shift->closed_at !== null) {
                $shifts[$date]['closed'] = max($shifts[$date]['closed'] ?? $shift->closed_at, $shift->closed_at);
            }
        }

        $orders = [];
        foreach (DB::table('orders')->where('created_at', '>=', $from)->where('created_at', '<', $until)
            ->where('payment_status', 'paid')->where('status', '!=', 'cancelled')
            ->orderBy('created_at')->get(['created_at', 'total_amount', 'order_type']) as $order) {
            $date = $day($order->created_at);
            $orders[$date][] = $order;
        }

        $staffing = $this->staffing->forDates($dates);
        $notes = $this->notes->forDates($dates);

        $bookings = [];
        foreach (DB::table('reservations')->where('reserved_at', '>=', $from)->where('reserved_at', '<', $until)
            ->whereNotIn('status', ['cancelled', 'no_show'])->get(['reserved_at', 'party_size']) as $booking) {
            $date = $day($booking->reserved_at);
            $bookings[$date]['count'] = ($bookings[$date]['count'] ?? 0) + 1;
            $bookings[$date]['guests'] = ($bookings[$date]['guests'] ?? 0) + (int) $booking->party_size;
        }

        $promos = DB::table('advertisements')->where('type', 'promo')
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<', $until))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', $from))
            ->get(['starts_at', 'ends_at']);
        $rentals = DB::table('rental_schedules')->whereIn('status', ['reserved', 'confirmed'])
            ->where('start_date', '<=', end($dates))->where('end_date', '>=', $dates[0])
            ->get(['stall_id', 'start_date', 'end_date']);

        // Cached observations only: the export never waits on the weather service
        $weather = $this->weather->serviceWeather($dates, $now, fetchLimit: 0);
        $soldOut = $this->stock->soldOutDays($from, $until);

        $features = [];
        foreach (array_keys($wanted) as $date) {
            $list = $orders[$date] ?? [];
            $count = count($list);
            $total = array_sum(array_map(fn ($order) => (float) $order->total_amount, $list));
            $early = array_sum(array_map(fn ($order) => (int) substr((string) $order->created_at, 11, 2) < self::EARLY_HOUR ? (float) $order->total_amount : 0.0, $list));
            $type = fn (string $kind) => $count === 0 ? null : round(100 * count(array_filter($list, fn ($order) => ($order->order_type ?? 'dine_in') === $kind)) / $count, 1);
            $shift = $shifts[$date] ?? null;
            $hours = isset($shift['opened'], $shift['closed'])
                ? round((strtotime((string) $shift['closed']) - strtotime((string) $shift['opened'])) / 3600, 2) : null;
            $staff = $staffing[$date] ?? null;
            $staffHours = $staff['staff_hours'] ?? null;
            $dayStart = $date.' 00:00:00';
            $dayEnd = $date.' 23:59:59';

            $features[$date] = [
                'shift_opened' => $clock($shift['opened'] ?? null),
                'shift_closed' => $clock($shift['closed'] ?? null),
                'shift_hours' => $hours,
                'first_order' => $count ? $clock($list[0]->created_at) : null,
                'last_order' => $count ? $clock($list[$count - 1]->created_at) : null,
                'paid_orders' => $count,
                'average_order' => $count ? round($total / $count, 2) : null,
                'sales_by_6pm_pct' => $total > 0 ? round(100 * $early / $total, 1) : null,
                'dine_in_pct' => $type('dine_in'),
                'takeout_pct' => $type('takeout'),
                'delivery_pct' => $type('delivery'),
                'staff_headcount' => $staff['headcount'] ?? null,
                'staff_hours' => $staffHours,
                'sales_per_staff_hour' => $staffHours > 0 ? round($total / $staffHours, 2) : null,
                // hris: estimated from payroll days worked in the pay period; manual: entered for the date
                'staff_source' => $staff['source'] ?? null,
                'reservations' => $bookings[$date]['count'] ?? 0,
                'reserved_guests' => $bookings[$date]['guests'] ?? 0,
                'promo_running' => $promos->contains(fn ($promo) => ($promo->starts_at === null || (string) $promo->starts_at <= $dayEnd)
                    && ($promo->ends_at === null || (string) $promo->ends_at >= $dayStart)) ? 1 : 0,
                'stalls_rented' => $rentals->filter(fn ($rental) => $day($rental->start_date) <= $date && $day($rental->end_date) >= $date)
                    ->pluck('stall_id')->unique()->count(),
                'rainy_service_hours' => $weather[$date]['rainy_hours'] ?? null,
                'sold_out_products' => count($soldOut[$date] ?? []),
                'day_note' => ServiceDayNotes::describe($notes[$date] ?? null) ?: null,
            ];
        }

        return $features;
    }
}
