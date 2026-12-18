<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AccountingSetting;
use App\Models\Bill;
use App\Models\BillInstallment;
use App\Models\FinancialTransaction;
use App\Services\BillSchedule;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BillController extends Controller
{
    private const MAX_OCCURRENCES = 62;

    private const MAX_BULK_ITEMS = 300;

    public function index(): JsonResponse
    {
        $this->checkAuth();
        $bills = Bill::with('installments')
            ->orderByRaw('CASE WHEN is_active = 0 THEN 1 ELSE 0 END, due_date')
            ->get()
            ->map(fn (Bill $b) => $this->format($b));

        return response()->json(['data' => $bills]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->checkAuth();
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'amount' => 'required|numeric|min:0.01',
            'frequency' => 'required|in:one_time,daily,weekly,bi_weekly,monthly,quarterly,semi_annual,annual',
            'due_date' => 'required|date',
            'category' => 'nullable|string|max:100',
            ...$this->classificationRules(),
            'is_installment' => 'boolean',
            'installment_count' => 'required_if:is_installment,true|nullable|integer|min:2|max:360',
        ]);

        if (! empty($data['is_installment']) && $data['frequency'] === 'one_time') {
            throw ValidationException::withMessages(['frequency' => 'Select an installment interval.']);
        }
        $bill = DB::transaction(function () use ($data) {
            $bill = Bill::create([...$data, 'user_id' => auth()->id()]);
            if ($bill->is_installment) {
                $this->generateInstallments($bill);
            }

            return $bill;
        });

        if ($bill->is_installment) {
            $bill->load('installments');
        }

        return response()->json(['data' => $this->format($bill)], 201);
    }

    public function update(Request $request, Bill $bill): JsonResponse
    {
        $this->checkAuth();
        $data = $request->validate([
            'name' => 'sometimes|string|max:255',
            'description' => 'nullable|string',
            'amount' => 'sometimes|numeric|min:0.01',
            'frequency' => 'sometimes|in:one_time,daily,weekly,bi_weekly,monthly,quarterly,semi_annual,annual',
            'due_date' => 'sometimes|date',
            'category' => 'nullable|string|max:100',
            ...$this->classificationRules(),
            'is_active' => 'boolean',
        ]);

        if ($bill->is_installment) {
            foreach (['amount', 'frequency', 'due_date'] as $field) {
                $current = $field === 'due_date' ? $bill->due_date->toDateString() : $bill->$field;
                if (isset($data[$field]) && $data[$field] != $current) {
                    throw ValidationException::withMessages([$field => 'Existing installment schedules are preserved. Edit the purchase name or classification here.']);
                }
            }
        } elseif ((isset($data['due_date']) && $data['due_date'] !== $bill->due_date->toDateString()) || (isset($data['frequency']) && $data['frequency'] !== $bill->frequency)) {
            $data['recurrence_anchor'] = $data['due_date'] ?? $bill->due_date;
        }
        $bill->update($data);

        return response()->json(['data' => $this->format($bill->fresh()->load('installments'))]);
    }

    public function destroy(Bill $bill): JsonResponse
    {
        $this->checkAuth();
        $bill->delete(); // cascades to installments

        return response()->json(null, 204);
    }

    public function pay(Request $request, Bill $bill): JsonResponse
    {
        $this->checkAuth();

        if ($bill->is_installment) {
            return response()->json(['message' => 'Use the installment pay endpoint for payment-plan bills.'], 422);
        }

        if (! $bill->is_active) {
            return response()->json(['message' => 'This bill is no longer active.'], 422);
        }

        $data = $request->validate([
            'amount' => 'nullable|numeric|min:0.01',
            'notes' => 'nullable|string',
            'payment_tender_id' => $this->paymentTenderRules(),
        ]);

        $paidAmount = isset($data['amount']) ? (float) $data['amount'] : (float) $bill->amount;

        DB::transaction(fn () => $this->recordBillPayment(
            $bill->id, $bill->due_date->toDateString(), $paidAmount, (int) $data['payment_tender_id'], $data['notes'] ?? null,
        ));

        return response()->json(['data' => $this->format($bill->fresh()->load('installments'))]);
    }

    public function payInstallment(Request $request, Bill $bill, BillInstallment $installment): JsonResponse
    {
        $this->checkAuth();

        if ($installment->bill_id !== $bill->id) {
            abort(404);
        }

        if ($installment->paid_at) {
            return response()->json(['message' => 'This installment is already paid.'], 422);
        }

        $data = $request->validate([
            'notes' => 'nullable|string',
            'payment_tender_id' => $this->paymentTenderRules(),
        ]);

        DB::transaction(fn () => $this->recordInstallmentPayment(
            $bill->id, $installment->id, (int) $data['payment_tender_id'], $data['notes'] ?? null,
        ));

        return response()->json(['data' => $this->format($bill->fresh()->load('installments'))]);
    }

    /**
     * Everything still owed up to the end of an accounting period (the current one by default): each unpaid
     * occurrence of a recurring bill, including ones already overdue, and each unpaid payment-plan installment.
     */
    public function payable(Request $request): JsonResponse
    {
        $this->checkAuth();
        $data = $request->validate([
            'start_date' => 'nullable|date|required_with:end_date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
        ]);
        [$start, $end] = isset($data['start_date'])
            ? [Carbon::parse($data['start_date'])->startOfDay(), Carbon::parse($data['end_date'])->startOfDay()]
            : AccountingSetting::periodContaining(Carbon::today());
        $startYmd = $start->toDateString();
        $endYmd = $end->toDateString();
        $today = Carbon::today()->toDateString();
        $items = [];

        foreach (Bill::with('installments')->where('is_active', true)->get() as $bill) {
            $base = ['bill_id' => $bill->id, 'name' => $bill->name, 'category' => $bill->category, 'frequency' => $bill->frequency];

            if ($bill->is_installment) {
                foreach ($bill->installments as $inst) {
                    $due = $inst->due_date->toDateString();
                    if ($inst->paid_at === null && $due <= $endYmd) {
                        $items[] = $base + [
                            'key' => "installment:{$inst->id}", 'installment_id' => $inst->id, 'due_date' => $due,
                            'label' => "Installment {$inst->installment_number}/{$bill->installment_count}",
                            'amount' => (float) $inst->amount, 'is_installment' => true, 'sequence' => 0,
                        ];
                    }
                }

                continue;
            }

            // Recurring bills are paid one occurrence at a time, oldest first
            $anchor = CarbonImmutable::parse($bill->recurrence_anchor ?? $bill->due_date);
            $due = CarbonImmutable::parse($bill->due_date);
            for ($n = 0; $due !== null && $due->toDateString() <= $endYmd && $n < self::MAX_OCCURRENCES; $n++) {
                $items[] = $base + [
                    'key' => "bill:{$bill->id}:{$due->toDateString()}", 'installment_id' => null, 'due_date' => $due->toDateString(),
                    'label' => null, 'amount' => (float) $bill->amount, 'is_installment' => false, 'sequence' => $n,
                ];
                $due = $this->occurrenceAfter($anchor, $bill->frequency, $due);
            }
        }

        $items = collect($items)
            ->map(fn ($i) => $i + ['overdue' => $i['due_date'] < $today, 'before_period' => $i['due_date'] < $startYmd])
            ->sortBy([['due_date', 'asc'], ['name', 'asc']])->values();

        return response()->json([
            'period' => ['start' => $startYmd, 'end' => $endYmd],
            'items' => $items,
            'total' => round($items->sum('amount'), 2),
        ]);
    }

    /**
     * Pay several bills at once with one payment method. All or nothing: if any item has changed since the list
     * was loaded, nothing is recorded. Each bill still gets its own expense entry in the ledger.
     */
    public function payBulk(Request $request): JsonResponse
    {
        $this->checkAuth();
        $data = $request->validate([
            'payment_tender_id' => $this->paymentTenderRules(),
            'notes' => 'nullable|string|max:500',
            'items' => 'required|array|min:1|max:'.self::MAX_BULK_ITEMS,
            'items.*.bill_id' => 'required|integer',
            'items.*.installment_id' => 'nullable|integer',
            'items.*.due_date' => 'nullable|date_format:Y-m-d|required_without:items.*.installment_id',
        ]);
        $tenderId = (int) $data['payment_tender_id'];
        $notes = $data['notes'] ?? null;

        $installments = collect($data['items'])->whereNotNull('installment_id');
        $occurrences = collect($data['items'])->whereNull('installment_id');
        if ($installments->pluck('installment_id')->duplicates()->isNotEmpty()
            || $occurrences->map(fn ($i) => $i['bill_id'].'|'.$i['due_date'])->duplicates()->isNotEmpty()) {
            throw ValidationException::withMessages(['items' => 'The same bill was selected twice.']);
        }

        $result = DB::transaction(function () use ($installments, $occurrences, $tenderId, $notes) {
            $paid = 0;
            $total = 0.0;

            foreach ($installments as $item) {
                $total += $this->recordInstallmentPayment((int) $item['bill_id'], (int) $item['installment_id'], $tenderId, $notes);
                $paid++;
            }

            // Oldest occurrence first, so each payment moves the bill on to the next one
            foreach ($occurrences->groupBy('bill_id') as $billId => $rows) {
                foreach ($rows->sortBy('due_date') as $item) {
                    $bill = Bill::find($billId);
                    abort_if(! $bill || $bill->is_installment, 422, 'One of the selected bills no longer exists. Refresh and try again.');
                    $total += $this->recordBillPayment((int) $billId, $item['due_date'], (float) $bill->amount, $tenderId, $notes);
                    $paid++;
                }
            }

            return ['paid' => $paid, 'total' => round($total, 2)];
        });

        return response()->json($result);
    }

    /** Records one occurrence of a recurring bill as paid and moves its due date on. Returns the amount paid. */
    private function recordBillPayment(int $billId, string $expectedDue, float $amount, int $tenderId, ?string $notes): float
    {
        $bill = Bill::whereKey($billId)->lockForUpdate()->firstOrFail();
        abort_if(
            ! $bill->is_active || $bill->due_date->toDateString() !== $expectedDue,
            409,
            "{$bill->name} has changed (it may already be paid for ".Carbon::parse($expectedDue)->format('M d').'). Refresh and try again.',
        );
        $ft = FinancialTransaction::create([
            'type' => 'expense',
            'payment_tender_id' => $tenderId,
            'amount' => $amount,
            'description' => 'Bill: '.$bill->name,
            'notes' => $notes ?? sprintf(
                '%s · Due %s · %s',
                ucfirst(str_replace('_', '-', $bill->frequency)),
                $bill->due_date->format('M d, Y'),
                $bill->category ?? ''
            ),
            'user_id' => auth()->id(),
            'transacted_at' => now(),
        ]);

        DB::table('bill_payments')->insert([
            'bill_id' => $bill->id, 'due_date' => $bill->due_date->toDateString(),
            'amount' => $amount, 'paid_at' => now(), 'financial_transaction_id' => $ft->id,
        ]);
        if (! $bill->recurrence_anchor) {
            $bill->update(['recurrence_anchor' => $bill->due_date]);
        }
        $next = $bill->nextDueDate();
        if ($next === null) {
            $bill->update(['is_active' => false, 'last_paid_at' => now()]);
        } else {
            $bill->update(['due_date' => $next->toDateString(), 'last_paid_at' => now()]);
        }

        return $amount;
    }

    /** Records one payment-plan installment as paid. Returns the amount paid. */
    private function recordInstallmentPayment(int $billId, int $installmentId, int $tenderId, ?string $notes): float
    {
        $bill = Bill::whereKey($billId)->lockForUpdate()->firstOrFail();
        $installment = BillInstallment::whereKey($installmentId)->where('bill_id', $bill->id)->lockForUpdate()->firstOrFail();
        abort_if($installment->paid_at !== null, 409, "{$bill->name} installment {$installment->installment_number} is already paid. Refresh and try again.");
        $ft = FinancialTransaction::create([
            'type' => 'expense',
            'payment_tender_id' => $tenderId,
            'amount' => (float) $installment->amount,
            'description' => "Bill: {$bill->name} — Installment {$installment->installment_number}/{$bill->installment_count}",
            'notes' => $notes ?? sprintf(
                'Due %s · %s',
                $installment->due_date->format('M d, Y'),
                $bill->category ?? ''
            ),
            'user_id' => auth()->id(),
            'transacted_at' => now(),
        ]);

        $installment->update([
            'paid_at' => now(),
            'financial_transaction_id' => $ft->id,
        ]);

        $allPaid = $bill->installments()->whereNull('paid_at')->doesntExist();
        $bill->update([
            'last_paid_at' => now(),
            'is_active' => ! $allPaid,
        ]);

        return (float) $installment->amount;
    }

    /** The scheduled occurrence that follows $after, or null when a one-time bill has none. */
    private function occurrenceAfter(CarbonImmutable $anchor, string $frequency, CarbonImmutable $after): ?CarbonImmutable
    {
        for ($index = 1; $next = BillSchedule::occurrence($anchor, $frequency, $index); $index++) {
            if ($next->toDateString() > $after->toDateString()) {
                return $next;
            }
        }

        return null;
    }

    public function summary(Request $request): JsonResponse
    {
        $this->checkAuth();
        $today = Carbon::today();
        [$periodStart, $periodEnd] = AccountingSetting::periodContaining($today);
        $startDate = $request->input('start_date')
            ? Carbon::parse($request->input('start_date'))->startOfDay()
            : $periodStart;
        $endDate = ($request->input('end_date')
            ? Carbon::parse($request->input('end_date'))
            : $periodEnd)->copy()->endOfDay();

        $bills = Bill::with('installments')->where('is_active', true)->get();
        $totalDue = 0.0;
        $overdue = 0.0;
        $count = 0;

        foreach ($bills as $bill) {
            if ($bill->is_installment) {
                foreach ($bill->installments->whereNull('paid_at') as $inst) {
                    $due = Carbon::parse($inst->due_date);
                    if ($due->between($startDate, $endDate)) {
                        $totalDue += (float) $inst->amount;
                        if ($due->lt($today)) {
                            $overdue += (float) $inst->amount;
                        }
                        $count++;
                    }
                }
            } else {
                $current = Carbon::parse($bill->due_date);
                // Advance until we reach the start of the date range
                while ($current->lt($startDate)) {
                    $next = $this->advance($current, $bill->frequency);
                    if ($next === null) {
                        $current = null;
                        break;
                    }
                    $current = $next;
                }
                if ($current === null) {
                    continue;
                }
                // Collect all occurrences within [startDate, endDate]
                while ($current !== null && $current->lte($endDate)) {
                    $totalDue += (float) $bill->amount;
                    if ($current->lt($today)) {
                        $overdue += (float) $bill->amount;
                    }
                    $count++;
                    $current = $this->advance($current, $bill->frequency);
                }
            }
        }

        return response()->json([
            'total_due' => round($totalDue, 2),
            'overdue' => round($overdue, 2),
            'upcoming' => round($totalDue - $overdue, 2),
            'count' => $count,
            'period' => ['start' => $startDate->toDateString(), 'end' => $endDate->toDateString()],
        ]);
    }

    public function forecast(Request $request): JsonResponse
    {
        $this->checkAuth();
        $months = min(max((int) $request->input('months', 3), 1), 12);
        $endDate = Carbon::today()->addMonths($months)->endOfMonth();

        $bills = Bill::with('installments')->where('is_active', true)->get();
        $entries = [];

        foreach ($bills as $bill) {
            if ($bill->is_installment) {
                foreach ($bill->installments->whereNull('paid_at') as $inst) {
                    $due = Carbon::parse($inst->due_date);
                    if ($due->lte($endDate)) {
                        $entries[] = [
                            'bill_id' => $bill->id,
                            'installment_id' => $inst->id,
                            'name' => $bill->name,
                            'label' => "#{$inst->installment_number}/{$bill->installment_count}",
                            'category' => $bill->category,
                            'amount' => (float) $inst->amount,
                            'due_date' => $inst->due_date->toDateString(),
                            'frequency' => $bill->frequency,
                            'is_installment' => true,
                            'status' => $inst->status(),
                        ];
                    }
                }
            } else {
                $current = Carbon::parse($bill->due_date);
                while ($current->lte($endDate)) {
                    $entries[] = [
                        'bill_id' => $bill->id,
                        'installment_id' => null,
                        'name' => $bill->name,
                        'label' => null,
                        'category' => $bill->category,
                        'amount' => (float) $bill->amount,
                        'due_date' => $current->toDateString(),
                        'frequency' => $bill->frequency,
                        'is_installment' => false,
                        'status' => ($current->isPast() && ! $current->isToday()) ? 'overdue'
                            : ($current->isToday() ? 'due_today' : 'upcoming'),
                    ];
                    $next = $this->advance($current, $bill->frequency);
                    if ($next === null) {
                        break;
                    }
                    $current = $next;
                }
            }
        }

        usort($entries, fn ($a, $b) => strcmp($a['due_date'], $b['due_date']));

        $byMonth = [];
        foreach ($entries as $entry) {
            $byMonth[substr($entry['due_date'], 0, 7)][] = $entry;
        }

        return response()->json([
            'entries' => $entries,
            'by_month' => $byMonth,
            'total_forecast' => round(array_sum(array_column($entries, 'amount')), 2),
            'months' => $months,
        ]);
    }

    private function generateInstallments(Bill $bill): void
    {
        $total = (float) $bill->amount;
        $count = (int) $bill->installment_count;
        $cents = (int) round($total * 100);
        $perCents = intdiv($cents, $count);
        $current = Carbon::parse($bill->due_date);

        for ($i = 1; $i <= $count; $i++) {
            // Last installment absorbs any rounding difference
            $amt = ($perCents + ($i <= $cents % $count ? 1 : 0)) / 100;
            BillInstallment::create([
                'bill_id' => $bill->id,
                'installment_number' => $i,
                'amount' => $amt,
                'due_date' => $current->toDateString(),
            ]);
            if ($i < $count) {
                $next = BillSchedule::occurrence(CarbonImmutable::parse($bill->due_date), $bill->frequency, $i);
                if ($next === null) {
                    break;
                }
                $current = Carbon::instance($next);
            }
        }
    }

    private function advance(Carbon $date, string $frequency): ?Carbon
    {
        return match ($frequency) {
            'one_time' => null,
            'daily' => $date->copy()->addDay(),
            'weekly' => $date->copy()->addWeek(),
            'bi_weekly' => $date->copy()->addWeeks(2),
            'monthly' => $date->copy()->addMonthNoOverflow(),
            'quarterly' => $date->copy()->addMonthsNoOverflow(3),
            'semi_annual' => $date->copy()->addMonthsNoOverflow(6),
            'annual' => $date->copy()->addYearNoOverflow(),
            default => null,
        };
    }

    private function format(Bill $b): array
    {
        $installments = $b->is_installment
            ? ($b->relationLoaded('installments') ? $b->installments : $b->installments()->get())
                ->map(fn ($i) => [
                    'id' => $i->id,
                    'installment_number' => $i->installment_number,
                    'amount' => (float) $i->amount,
                    'due_date' => $i->due_date->toDateString(),
                    'paid_at' => $i->paid_at?->toDateTimeString(),
                    'status' => $i->status(),
                ])->values()
            : collect([]);

        $paidCount = $b->is_installment ? $installments->whereNotNull('paid_at')->count() : null;

        return [
            'id' => $b->id,
            'name' => $b->name,
            'description' => $b->description,
            'amount' => (float) $b->amount,
            'frequency' => $b->frequency,
            'due_date' => $b->due_date?->toDateString(),
            'category' => $b->category,
            'usage' => $b->usage, 'business_percentage' => $b->business_percentage,
            'payment_type' => $b->payment_type, 'is_estimated' => (bool) $b->is_estimated,
            'is_active' => (bool) $b->is_active,
            'is_installment' => (bool) $b->is_installment,
            'installment_count' => $b->installment_count,
            'installments_paid' => $paidCount,
            'last_paid_at' => $b->last_paid_at?->toDateTimeString(),
            'status' => $b->status(),
            'installments' => $installments,
        ];
    }

    public function dashboard(Request $request): JsonResponse
    {
        $this->checkAuth();
        $data = $request->validate(['months' => 'nullable|integer|in:6,12']);

        return response()->json((new BillSchedule)->report((int) ($data['months'] ?? 6)));
    }

    private function paymentTenderRules(): array
    {
        return ['bail', 'required', 'integer', Rule::exists('payment_tenders', 'id')->where('is_active', true)];
    }

    private function classificationRules(): array
    {
        return [
            'usage' => 'nullable|in:business,personal,shared',
            'business_percentage' => 'nullable|numeric|min:0|max:100',
            'payment_type' => 'nullable|in:fixed,variable,planned',
            'is_estimated' => 'boolean',
        ];
    }

    public function categories(Request $request): JsonResponse
    {
        $this->checkAuth();
        $data = $request->validate([
            'name' => 'required|string|max:100', 'previous_name' => 'nullable|string|max:100',
            'bill_ids' => 'sometimes|array', 'bill_ids.*' => 'integer|exists:bills,id',
        ]);
        $name = trim($data['name']);
        abort_if($name === '', 422, 'Enter a category name.');
        DB::transaction(function () use ($data, $name) {
            DB::table('bill_categories')->insertOrIgnore(['name' => $name]);
            if (! empty($data['previous_name'])) {
                $query = Bill::where('category', $data['previous_name']);
                if ($data['previous_name'] === 'Uncategorized') {
                    $query->orWhereNull('category')->orWhere('category', '');
                }
                $query->update(['category' => $name]);
                DB::table('bill_categories')->where('name', $data['previous_name'])->where('name', '!=', $name)->delete();
            }
            if (isset($data['bill_ids'])) {
                Bill::whereIn('id', $data['bill_ids'])->update(['category' => $name]);
            }
        });

        return response()->json(['name' => $name]);
    }

    private function checkAuth(): void
    {
        if (! auth()->user()?->hasAnyRole('admin', 'auditor')) {
            abort(403);
        }
    }
}
