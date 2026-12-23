<?php

namespace App\Http\Controllers;

use App\Models\OperatingDay;
use App\Models\PayrollRecord;
use App\Models\StaffSchedule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Self-service for the signed-in person: the HRIS employee records linked to their login, their payroll
 * history, and their plotted schedule. Shows only their own data, whatever their role.
 */
class MyPayPageController extends Controller
{
    public function index(): Response
    {
        $user = auth()->user();
        $employees = $user->employees()->orderByDesc('is_active')->orderBy('name')->get();

        $payroll = PayrollRecord::with('employee:id,name,position')
            ->whereIn('employee_id', $employees->pluck('id'))
            ->orderByDesc('period_end')->orderByDesc('id')
            ->limit(60)
            ->get();

        $from = today()->subDays(14)->toDateString();
        $to = today()->addDays(60)->toDateString();

        $schedule = StaffSchedule::where('user_id', $user->id)
            ->whereDate('end_date', '>=', $from)
            ->whereDate('start_date', '<=', $to)
            ->orderBy('start_date')->orderBy('start_time')
            ->get();

        $closedDays = OperatingDay::where('is_open', false)
            ->whereBetween('date', [today()->toDateString(), $to])
            ->orderBy('date')
            ->get();

        $paid = $payroll->where('status', 'paid');

        return Inertia::render('MyPay', [
            'employees' => $employees->map(fn ($e) => [
                'id' => $e->id,
                'name' => $e->name,
                'position' => $e->position,
                'employment_type' => $e->employment_type,
                'salary_type' => $e->salary_type,
                'base_rate' => (float) $e->base_rate,
                'is_active' => (bool) $e->is_active,
                'hired_at' => $e->hired_at?->toDateString(),
            ])->values(),
            'payroll' => $payroll->map(fn ($r) => [
                'id' => $r->id,
                'employee_id' => $r->employee_id,
                'employee_name' => $r->employee?->name,
                'position' => $r->employee?->position,
                'period_start' => $r->period_start?->toDateString(),
                'period_end' => $r->period_end?->toDateString(),
                'days_worked' => (float) $r->days_worked,
                'gross_pay' => (float) $r->gross_pay,
                'deductions' => (float) $r->deductions,
                'net_pay' => (float) $r->net_pay,
                'status' => $r->status,
                'notes' => $r->notes,
                'paid_at' => $r->paid_at?->toDateTimeString(),
            ])->values(),
            'totals' => [
                'year_net_paid' => round((float) $paid->filter(fn ($r) => $r->paid_at?->year === now()->year)->sum('net_pay'), 2),
                'pending_net' => round((float) $payroll->where('status', '!=', 'paid')->sum('net_pay'), 2),
                'last_paid' => $paid->sortByDesc('paid_at')->first()?->paid_at?->toDateTimeString(),
            ],
            'schedule' => $schedule->map(fn ($e) => [
                'id' => $e->id,
                'type' => $e->type,
                'start_date' => $e->start_date->toDateString(),
                'end_date' => $e->end_date->toDateString(),
                'start_time' => $e->start_time ? substr($e->start_time, 0, 5) : null,
                'end_time' => $e->end_time ? substr($e->end_time, 0, 5) : null,
                'note' => $e->note,
                'approval_status' => $e->approval_status,
            ])->values(),
            'closedDays' => $closedDays->map(fn ($d) => [
                'date' => substr((string) $d->date, 0, 10),
                'note' => $d->note,
            ])->values(),
        ]);
    }
}
