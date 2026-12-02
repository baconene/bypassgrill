<?php

namespace App\Services;

use App\Models\Bill;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class BillSchedule
{
    public static function occurrence(CarbonImmutable $anchor, string $frequency, int $index): ?CarbonImmutable
    {
        return match ($frequency) {
            'one_time' => $index === 0 ? $anchor : null,
            'daily' => $anchor->addDays($index),
            'weekly' => $anchor->addDays(7 * $index),
            'bi_weekly' => $anchor->addDays(14 * $index),
            'monthly' => $anchor->addMonthsNoOverflow($index),
            'quarterly' => $anchor->addMonthsNoOverflow(3 * $index),
            'semi_annual' => $anchor->addMonthsNoOverflow(6 * $index),
            'annual' => $anchor->addYearsNoOverflow($index),
            default => null,
        };
    }

    public function report(int $months): array
    {
        $timezone = config('app.timezone') ?: 'Asia/Manila';
        $today = CarbonImmutable::today($timezone);
        $end = $today->startOfMonth()->addMonths($months)->subDay();
        $entries = [];
        $bills = Bill::with('installments')->get();
        $payments = DB::table('bill_payments')->get()->groupBy('bill_id');
        foreach ($bills as $bill) {
            $base = [
                'bill_id' => $bill->id, 'name' => $bill->name,
                'category' => $bill->category ?: 'Uncategorized',
                'usage' => $bill->usage, 'business_percentage' => $bill->business_percentage,
                'payment_type' => $bill->is_installment ? 'installment' : ($bill->payment_type ?: ($bill->frequency === 'one_time' ? 'planned' : 'fixed')),
                'is_estimated' => (bool) $bill->is_estimated, 'frequency' => $bill->frequency,
            ];
            if ($bill->is_installment) {
                foreach ($bill->installments as $inst) {
                    $entries[] = $base + [
                        'key' => 'i'.$inst->id, 'installment_id' => $inst->id,
                        'number' => $inst->installment_number, 'count' => $bill->installment_count,
                        'amount' => (float) $inst->amount, 'due_date' => $inst->due_date->toDateString(),
                        'paid_at' => $inst->paid_at?->toDateString(),
                        'payment_date_known' => $inst->financial_transaction_id !== null,
                        'can_pay' => ! $inst->paid_at,
                    ];
                }

                continue;
            }
            foreach ($payments->get($bill->id, collect()) as $payment) {
                $entries[] = $base + [
                    'key' => 'p'.$payment->id, 'installment_id' => null, 'number' => null, 'count' => null,
                    'amount' => (float) $payment->amount, 'due_date' => $payment->due_date,
                    'paid_at' => substr($payment->paid_at, 0, 10), 'payment_date_known' => true, 'can_pay' => false,
                ];
            }
            if (! $bill->is_active) {
                continue;
            }
            $anchor = CarbonImmutable::parse($bill->recurrence_anchor ?? $bill->due_date, $timezone);
            // Keep the next known obligation even when it falls beyond the chart horizon.
            $scheduleEnd = $end->max(CarbonImmutable::parse($bill->due_date, $timezone));
            for ($index = 0; ($due = self::occurrence($anchor, $bill->frequency, $index)) && $due->lte($scheduleEnd); $index++) {
                if ($due->toDateString() < $bill->due_date->toDateString()) {
                    continue;
                }
                $entries[] = $base + [
                    'key' => 'b'.$bill->id.'-'.$due->toDateString(), 'installment_id' => null, 'number' => null, 'count' => null,
                    'amount' => (float) $bill->amount, 'due_date' => $due->toDateString(), 'paid_at' => null,
                    'payment_date_known' => true, 'can_pay' => $due->toDateString() === $bill->due_date->toDateString(),
                ];
            }
        }
        usort($entries, fn ($a, $b) => strcmp($a['due_date'], $b['due_date']));

        return [
            'today' => $today->toDateString(), 'timezone' => $timezone, 'end_date' => $end->toDateString(),
            'entries' => $entries,
            'categories' => collect(['Uncategorized'])
                ->merge(DB::table('bill_categories')->pluck('name'))->merge($bills->pluck('category')->filter())->unique()->sort()->values(),
            'cash_forecast' => null,
            'historical_forecasts' => false,
        ];
    }
}
