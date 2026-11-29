<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Crew per service date, from the HRIS. Payroll records hold days worked per employee per pay period but no daily
 * attendance, so each employee counts on a date as their share of the period's service dates worked (6 of 6 days =
 * 1 person every night; 3 of 6 = half a person on average). That shows a thin or full period, not who was in on a
 * given night: a short-staffed night is caught by the end-of-shift note. A staffing figure entered by hand for a
 * date (service_day_staffing) wins over the estimate.
 */
class HrisStaffing
{
    /**
     * @param  list<string>  $dates
     * @return array<string, array{headcount: float, staff_hours: float, employees: int, source: string}>
     */
    public function forDates(array $dates): array
    {
        if ($dates === []) {
            return [];
        }
        sort($dates);
        $first = $dates[0];
        $last = end($dates);
        $day = fn ($value) => substr((string) $value, 0, 10);

        $records = DB::table('payroll_records')->where('period_start', '<=', $last)->where('period_end', '>=', $first)
            ->where('days_worked', '>', 0)->get(['employee_id', 'period_start', 'period_end', 'days_worked']);

        // Service dates (any day with sales) inside every period those records cover
        $serviceDays = [];
        if ($records->isNotEmpty()) {
            $serviceDays = DB::table('financial_transactions')->where('type', 'payment')->where('amount', '>', 0)
                ->where('transacted_at', '>=', $day($records->min('period_start')).' 00:00:00')
                ->where('transacted_at', '<=', $day($records->max('period_end')).' 23:59:59')
                ->selectRaw('DATE(transacted_at) as day')->distinct()->pluck('day')->map($day)->all();
            sort($serviceDays);
        }

        $shiftHours = $this->shiftHours($first, $last);
        $defaultHours = max(1, (int) config('services.store_weather.closes_hour', 22) - (int) config('services.store_weather.opens_hour', 15));

        $result = [];
        foreach ($dates as $date) {
            $headcount = 0.0;
            $employees = [];
            foreach ($records as $record) {
                $start = $day($record->period_start);
                $end = $day($record->period_end);
                if ($date < $start || $date > $end) {
                    continue;
                }
                $open = count(array_filter($serviceDays, fn ($d) => $d >= $start && $d <= $end));
                // No sales recorded in the period (or more days worked than service dates): count them as in
                $headcount += $open > 0 ? min(1.0, (float) $record->days_worked / $open) : 1.0;
                $employees[$record->employee_id] = true;
            }
            if ($employees !== []) {
                $headcount = round($headcount, 1);
                $result[$date] = [
                    'headcount' => $headcount,
                    'staff_hours' => round($headcount * ($shiftHours[$date] ?? $defaultHours), 2),
                    'employees' => count($employees),
                    'source' => 'hris',
                ];
            }
        }

        foreach (DB::table('service_day_staffing')->whereIn('service_date', $dates)->get(['service_date', 'headcount', 'staff_hours']) as $row) {
            $result[$day($row->service_date)] = [
                'headcount' => (float) $row->headcount, 'staff_hours' => (float) $row->staff_hours,
                'employees' => (int) $row->headcount, 'source' => 'manual',
            ];
        }
        ksort($result);

        return $result;
    }

    /** Hours the deposit-control shift ran on each date, when it was opened and closed. */
    private function shiftHours(string $first, string $last): array
    {
        $hours = [];
        foreach (DB::table('deposit_controls')->where('opened_at', '>=', $first.' 00:00:00')->where('opened_at', '<=', $last.' 23:59:59')
            ->whereNotNull('closed_at')->get(['opened_at', 'closed_at']) as $shift) {
            $date = substr((string) $shift->opened_at, 0, 10);
            $length = (strtotime((string) $shift->closed_at) - strtotime((string) $shift->opened_at)) / 3600;
            // Ignore shifts closed far later (left open overnight) or opened by mistake
            if ($length >= 2 && $length <= 16) {
                $hours[$date] = max($hours[$date] ?? 0, $length);
            }
        }

        return $hours;
    }
}
