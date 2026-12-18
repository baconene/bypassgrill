<?php
namespace App\Http\Controllers\Api\V1;
use App\Http\Controllers\Controller;
use App\Models\AccountingSetting;
use App\Models\FinancialTransaction;
use App\Models\PaymentTender;
use App\Services\OrderService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FinancialTransactionController extends Controller {
    public function index(Request $request, bool $includeTransfers = true): JsonResponse {
        $this->checkReports();
        $includeAssetDeductions = $request->boolean('include_asset_deductions', true);

        $noAssetDeductions = fn ($q) => $q->where('type', '!=', 'asset_deduction');

        $openingBalance = 0.0;
        if ($request->start_date) {
            $openingBalance = (float) (FinancialTransaction::where('type', '!=', 'order')
                ->when(! $includeAssetDeductions, $noAssetDeductions)
                ->whereDate('transacted_at', '<', $request->start_date)
                ->selectRaw("SUM(CASE WHEN type IN ('payment','income_adjustment') THEN amount WHEN type IN ('transfer_in','transfer_out') THEN 0 ELSE -amount END) as bal")
                ->value('bal') ?? 0);
        }

        $periodTx = FinancialTransaction::where('type', '!=', 'order')
            ->when(! $includeAssetDeductions, $noAssetDeductions)
            ->when($request->start_date, fn ($q) => $q->whereDate('transacted_at', '>=', $request->start_date))
            ->when($request->end_date,   fn ($q) => $q->whereDate('transacted_at', '<=', $request->end_date))
            ->orderBy('transacted_at')->orderBy('id')
            ->select(['id', 'type', 'amount'])
            ->get();

        $bal    = $openingBalance;
        $balMap = [];
        foreach ($periodTx as $tx) {
            if (! $tx->isTransfer()) {
                $bal = round($bal + (in_array($tx->type, ['payment', 'income_adjustment'])
                    ? (float) $tx->amount : -(float) $tx->amount), 2);
            }
            $balMap[$tx->id] = $bal;
        }

        $q = FinancialTransaction::with(['order', 'tender', 'user'])
            ->where('type', '!=', 'order')
            ->when(! $includeTransfers, fn ($q) => $q->whereNotIn('type', FinancialTransaction::TRANSFER_TYPES))
            ->when(! $includeAssetDeductions, $noAssetDeductions)
            ->orderByDesc('transacted_at')
            ->orderByDesc('id');

        if ($request->type === 'internal_transfer') {
            $q->whereIn('type', FinancialTransaction::TRANSFER_TYPES);
        } elseif ($request->type) {
            $q->where('type', $request->type);
        }
        if ($request->start_date)         $q->whereDate('transacted_at', '>=', $request->start_date);
        if ($request->end_date)           $q->whereDate('transacted_at', '<=', $request->end_date);
        if ($request->payment_tender_id)  $q->where('payment_tender_id', $request->payment_tender_id);

        // Searched here rather than in the browser, or it would only ever look at the
        // twenty rows of the page you happen to be on. Same fields the ledger shows.
        //
        // ESCAPE is spelled out because SQLite has no default escape character, so a
        // customer called "100%" would otherwise match every row in the ledger. The
        // escape character is "!" rather than a backslash: MySQL treats a backslash as
        // an escape inside string literals, so ESCAPE '\' there is a syntax error while
        // SQLite needs exactly that. "!" needs no quoting on either. The column names
        // are literals; only the term is bound.
        if ($request->filled('search')) {
            $term = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($request->search)).'%';
            $like = fn ($query, string $column, string $boolean = 'and') => $query
                ->whereRaw("{$column} LIKE ? ESCAPE '!'", [$term], $boolean);

            $q->where(function ($w) use ($like) {
                $like($w, 'description');
                $like($w, 'type', 'or');
                $w->orWhereHas('tender', fn ($t) => $like($t, 'name'))
                    ->orWhereHas('user', fn ($u) => $like($u, 'name'))
                    ->orWhereHas('order', fn ($o) => $like($o, 'customer_name'));
            });
        }

        // Sorting belongs with the paging for the same reason: sorting one page of a
        // 29-page ledger by amount does not give you the largest amounts.
        $sortable = ['transacted_at', 'amount', 'type', 'description'];
        if (in_array($request->sort, $sortable, true)) {
            $direction = $request->direction === 'asc' ? 'asc' : 'desc';
            $q->reorder($request->sort, $direction)->orderByDesc('id');
        }

        $paginated = $q->paginate(20)->withQueryString();
        $paginated->getCollection()->transform(function ($tx) use ($balMap) {
            $tx->financial_balance = $balMap[$tx->id] ?? null;
            return $tx;
        });

        return response()->json($paginated);
    }

    public function summary(Request $request): JsonResponse {
        $this->checkReports();
        $start                  = $request->start_date ? Carbon::parse($request->start_date)->startOfDay() : Carbon::today()->startOfDay();
        $end                    = $request->end_date   ? Carbon::parse($request->end_date)->endOfDay()     : Carbon::today()->endOfDay();
        $includeAssetDeductions = $request->boolean('include_asset_deductions', true);

        $noAssetDeductions = fn ($q) => $q->where('type', '!=', 'asset_deduction');

        $rows = FinancialTransaction::selectRaw('type, SUM(amount) as total, COUNT(*) as count')
            ->whereBetween('transacted_at', [$start, $end])
            ->where('type', '!=', 'order')
            ->when(! $includeAssetDeductions, $noAssetDeductions)
            ->groupBy('type')
            ->get()
            ->keyBy('type');

        $byTender = FinancialTransaction::where('type', 'payment')
            ->whereBetween('transacted_at', [$start, $end])
            ->with('tender')
            ->selectRaw('payment_tender_id, SUM(amount) as total, COUNT(*) as count')
            ->groupBy('payment_tender_id')
            ->get()
            ->map(fn($r) => [
                'tender' => $r->tender?->name ?? 'Unknown',
                'total'  => (float) $r->total,
                'count'  => $r->count,
            ]);

        $netByTender = FinancialTransaction::whereBetween('transacted_at', [$start, $end])
            ->where('type', '!=', 'order')
            ->when(! $includeAssetDeductions, $noAssetDeductions)
            ->with('tender')
            ->selectRaw("payment_tender_id,
                SUM(CASE WHEN type IN ('payment','income_adjustment') THEN amount ELSE 0 END) as total_in,
                SUM(CASE WHEN type IN ('expense','payroll','asset_deduction','payout_share') THEN amount ELSE 0 END) as total_out,
                SUM(CASE WHEN type = 'transfer_in' THEN amount WHEN type = 'transfer_out' THEN -amount ELSE 0 END) as transfer_net,
                SUM(CASE WHEN type IN ('transfer_in','transfer_out') THEN 0 ELSE 1 END) as cnt")
            ->groupBy('payment_tender_id')
            ->get()
            ->map(fn($r) => [
                'tender'    => $r->payment_tender_id ? ($r->tender?->name ?? 'Unknown') : 'Untagged',
                'total_in'  => round((float) $r->total_in,  2),
                'total_out' => round((float) $r->total_out, 2),
                'net'       => round((float) $r->total_in - (float) $r->total_out, 2),
                'transfer_net' => round((float) $r->transfer_net, 2),
                'count'     => (int) $r->cnt,
            ])
            ->sortByDesc('net')
            ->values();

        $incomeAdj       = (float)($rows['income_adjustment']?->total ?? 0);
        $expenses        = (float)($rows['expense']?->total ?? 0);
        $payments        = (float)($rows['payment']?->total ?? 0);
        $payroll         = (float)($rows['payroll']?->total ?? 0);
        $assetDeductions = (float)($rows['asset_deduction']?->total ?? 0);
        $payoutShare     = (float)($rows['payout_share']?->total ?? 0);

        $balanceAsOfEnd = (float) (FinancialTransaction::where('type', '!=', 'order')
            ->when(! $includeAssetDeductions, $noAssetDeductions)
            ->whereDate('transacted_at', '<=', $end->toDateString())
            ->selectRaw("SUM(CASE WHEN type IN ('payment','income_adjustment') THEN amount WHEN type IN ('transfer_in','transfer_out') THEN 0 ELSE -amount END) as bal")
            ->value('bal') ?? 0.0);

        // Balance brought forward: everything before the period, so opening + net = closing.
        $openingBalance = (float) (FinancialTransaction::where('type', '!=', 'order')
            ->when(! $includeAssetDeductions, $noAssetDeductions)
            ->whereDate('transacted_at', '<', $start->toDateString())
            ->selectRaw("SUM(CASE WHEN type IN ('payment','income_adjustment') THEN amount WHEN type IN ('transfer_in','transfer_out') THEN 0 ELSE -amount END) as bal")
            ->value('bal') ?? 0.0);

        // Running balance per tender as of end date (cumulative, not period-only).
        $balByTender = FinancialTransaction::where('type', '!=', 'order')
            ->when(! $includeAssetDeductions, $noAssetDeductions)
            ->whereDate('transacted_at', '<=', $end->toDateString())
            ->with('tender')
            ->selectRaw("payment_tender_id,
                SUM(CASE WHEN type IN ('payment','income_adjustment','transfer_in') THEN amount ELSE -amount END) as balance,
                COUNT(*) as cnt")
            ->groupBy('payment_tender_id')
            ->get()
            ->map(fn ($r) => [
                'tender'  => $r->payment_tender_id ? ($r->tender?->name ?? 'Unknown') : 'Untagged',
                'balance' => round((float) $r->balance, 2),
                'count'   => (int) $r->cnt,
            ])
            ->sortByDesc('balance')
            ->values();

        return response()->json([
            'period'                  => ['start' => $start->toDateString(), 'end' => $end->toDateString()],
            'payments'                => ['total' => $payments,         'count' => (int) ($rows['payment']?->count          ?? 0)],
            'expenses'                => ['total' => $expenses,         'count' => (int) ($rows['expense']?->count          ?? 0)],
            'income_adjustments'      => ['total' => $incomeAdj,        'count' => (int) ($rows['income_adjustment']?->count ?? 0)],
            'payroll'                 => ['total' => $payroll,          'count' => (int) ($rows['payroll']?->count          ?? 0)],
            'asset_deductions'        => ['total' => $assetDeductions,  'count' => (int) ($rows['asset_deduction']?->count  ?? 0)],
            'net'                     => $payments + $incomeAdj - $expenses - $payroll - $assetDeductions - $payoutShare,
            'payout_shares'           => ['total' => $payoutShare, 'count' => (int) ($rows['payout_share']?->count ?? 0)],
            'opening_balance'         => $openingBalance,
            'balance_as_of_end'       => $balanceAsOfEnd,
            'balance_by_tender'       => $balByTender,
            'by_tender'               => $byTender,
            'net_by_tender'           => $netByTender,
            'include_asset_deductions' => $includeAssetDeductions,
        ]);
    }

    /**
     * The selected period and the ones before it, back to back, with a balance carried forward:
     * each period's opening is the previous period's closing. A whole or month-to-date calendar
     * month steps by calendar months; any other range steps by its own length in days.
     * With accounting=1 it steps by accounting periods instead, ending with the one that
     * contains end_date.
     */
    public function periods(Request $request): JsonResponse {
        $this->checkReports();
        $data = $request->validate([
            'start_date' => 'required|date',
            'end_date'   => 'required|date|after_or_equal:start_date',
            'count'      => 'nullable|integer|min:2|max:12',
        ]);
        $includeAssetDeductions = $request->boolean('include_asset_deductions', true);
        $count = (int) ($data['count'] ?? 6);
        $start = Carbon::parse($data['start_date'])->startOfDay();
        $end   = Carbon::parse($data['end_date'])->startOfDay();

        $accounting = $request->boolean('accounting');
        $startDay   = AccountingSetting::startDay();
        $monthly = ! $accounting && $start->day === 1 && $start->isSameMonth($end)
            && ($end->isSameDay($start->copy()->endOfMonth()) || $end->isToday());
        $days = (int) abs($start->diffInDays($end)) + 1;

        $ranges = [];
        [$currentStart] = AccountingSetting::periodContaining($end, $startDay);
        for ($i = 0; $i < $count; $i++) {
            if ($accounting) {
                $s = $currentStart->copy()->subMonthsNoOverflow($i);
                $e = $s->copy()->addMonthNoOverflow()->subDay();
            } elseif ($monthly) {
                $s = $start->copy()->subMonthsNoOverflow($i);
                $e = $i === 0 ? $end->copy() : $s->copy()->endOfMonth()->startOfDay();
            } else {
                $e = $end->copy()->subDays($days * $i);
                $s = $e->copy()->subDays($days - 1);
            }
            $ranges[] = [$s, $e];
        }
        $ranges = array_reverse($ranges);

        $base = fn () => FinancialTransaction::where('type', '!=', 'order')
            ->when(! $includeAssetDeductions, fn ($q) => $q->where('type', '!=', 'asset_deduction'));

        $balance = round((float) ($base()
            ->whereDate('transacted_at', '<', $ranges[0][0]->toDateString())
            ->selectRaw("SUM(CASE WHEN type IN ('payment','income_adjustment') THEN amount WHEN type IN ('transfer_in','transfer_out') THEN 0 ELSE -amount END) as bal")
            ->value('bal') ?? 0), 2);

        $rows = [];
        foreach ($ranges as $index => [$s, $e]) {
            $totals = $base()
                ->whereDate('transacted_at', '>=', $s->toDateString())
                ->whereDate('transacted_at', '<=', $e->toDateString())
                ->selectRaw("COALESCE(SUM(CASE WHEN type IN ('payment','income_adjustment') THEN amount ELSE 0 END), 0) as money_in,
                    COALESCE(SUM(CASE WHEN type IN ('payment','income_adjustment','transfer_in','transfer_out') THEN 0 ELSE amount END), 0) as money_out,
                    SUM(CASE WHEN type IN ('transfer_in','transfer_out') THEN 0 ELSE 1 END) as cnt")
                ->first();
            $in  = round((float) $totals->money_in, 2);
            $out = round((float) $totals->money_out, 2);
            $net = round($in - $out, 2);

            $rows[] = [
                'start'      => $s->toDateString(),
                'end'        => $e->toDateString(),
                'opening'    => $balance,
                'money_in'   => $in,
                'money_out'  => $out,
                'net'        => $net,
                'closing'    => round($balance + $net, 2),
                'count'      => (int) $totals->cnt,
                'is_current' => $index === count($ranges) - 1,
            ];
            $balance = round($balance + $net, 2);
        }

        return response()->json([
            'granularity' => $accounting ? 'accounting' : ($monthly ? 'month' : ($days === 1 ? 'day' : ($days === 7 ? 'week' : 'period'))),
            'period_days' => $days,
            'period_start_day' => $startDay,
            'rows'        => $rows,
        ]);
    }

    public function weeklyCashFlow(Request $request): JsonResponse
    {
        $this->checkReports();

        $data = $request->validate([
            'start_date' => 'required|date_format:Y-m-d',
            'end_date' => 'required|date_format:Y-m-d|after_or_equal:start_date|before_or_equal:today',
        ]);
        $start = Carbon::parse($data['start_date'])->startOfDay();
        $end = Carbon::parse($data['end_date'])->startOfDay();
        if ($start->diffInDays($end) > 365) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'end_date' => 'Choose a date range of no more than 366 days.',
            ]);
        }

        $includeAssets = $request->boolean('include_asset_deductions', true);
        $base = fn () => FinancialTransaction::query()
            ->where('type', '!=', 'order')
            ->when(! $includeAssets, fn ($q) => $q->where('type', '!=', 'asset_deduction'));

        $cents = static fn ($amount): int => (int) round((float) $amount * 100);
        $opening = $balance = $cents($base()
            ->where('transacted_at', '<', $start)
            ->selectRaw("SUM(CASE WHEN type IN ('payment','income_adjustment') THEN amount WHEN type IN ('transfer_in','transfer_out') THEN 0 ELSE -amount END) as bal")
            ->value('bal'));

        // Preserve the actual ledger balance. Flag legacy descriptions for review;
        // a description alone cannot establish that both transfer legs were posted.
        $daily = $base()
            ->where('transacted_at', '>=', $start)
            ->where('transacted_at', '<', $end->copy()->addDay())
            ->selectRaw("DATE(transacted_at) as day,
                SUM(CASE WHEN type = 'payment' THEN amount ELSE 0 END) as payments,
                SUM(CASE WHEN type = 'income_adjustment' THEN amount ELSE 0 END) as adjustments,
                SUM(CASE WHEN type NOT IN ('payment','income_adjustment','transfer_in','transfer_out') THEN amount ELSE 0 END) as money_out,
                SUM(CASE WHEN type = 'income_adjustment' AND (
                    LOWER(description) LIKE 'transfer from %' OR LOWER(description) LIKE 'tender rebalance%'
                ) THEN amount ELSE 0 END) as flagged_adjustments")
            ->groupByRaw('DATE(transacted_at)')
            ->get()->keyBy('day');

        $rows = [];
        $paymentTotal = $adjustmentTotal = $outTotal = $flaggedTotal = 0;
        for ($from = $start->copy(); $from->lte($end); $from = $to->copy()->addDay()) {
            $to = $from->copy()->endOfWeek(Carbon::SUNDAY)->startOfDay();
            if ($to->gt($end)) {
                $to = $end->copy();
            }

            $payments = $adjustments = $out = $flagged = 0;
            for ($day = $from->copy(); $day->lte($to); $day->addDay()) {
                $row = $daily->get($day->toDateString());
                $payments += $cents($row?->payments);
                $adjustments += $cents($row?->adjustments);
                $out += $cents($row?->money_out);
                $flagged += $cents($row?->flagged_adjustments);
            }

            $in = $payments + $adjustments;
            $net = $in - $out;
            $rows[] = [
                'start' => $from->toDateString(),
                'end' => $to->toDateString(),
                'partial' => ! $from->isMonday() || ! $to->isSunday() || $to->isToday(),
                'opening' => $balance / 100,
                'customer_payments' => $payments / 100,
                'income_adjustments' => $adjustments / 100,
                'flagged_adjustments' => $flagged / 100,
                'money_in' => $in / 100,
                'money_out' => $out / 100,
                'net' => $net / 100,
                'closing' => ($balance + $net) / 100,
            ];

            $balance += $net;
            $paymentTotal += $payments;
            $adjustmentTotal += $adjustments;
            $outTotal += $out;
            $flaggedTotal += $flagged;
        }

        return response()->json([
            'rows' => $rows,
            'totals' => [
                'opening' => $opening / 100,
                'closing' => $balance / 100,
                'net' => ($balance - $opening) / 100,
                'customer_payments' => $paymentTotal / 100,
                'income_adjustments' => $adjustmentTotal / 100,
                'flagged_adjustments' => $flaggedTotal / 100,
                'money_in' => ($paymentTotal + $adjustmentTotal) / 100,
                'money_out' => $outTotal / 100,
            ],
        ]);
    }

    public function daily(Request $request): JsonResponse {
        $this->checkReports();
        $days  = min((int) $request->get('days', 30), 90);
        $end   = Carbon::today()->endOfDay();
        $start = Carbon::today()->subDays($days - 1)->startOfDay();

        // All-time running balance up to the day before this window
        $openingBalance = (float) (FinancialTransaction::where('type', '!=', 'order')
            ->whereDate('transacted_at', '<', $start->toDateString())
            ->selectRaw("SUM(CASE WHEN type IN ('payment','income_adjustment') THEN amount WHEN type IN ('transfer_in','transfer_out') THEN 0 ELSE -amount END) as bal")
            ->value('bal') ?? 0);

        $rows = FinancialTransaction::where('type', '!=', 'order')
            ->whereBetween('transacted_at', [$start, $end])
            ->selectRaw("DATE(transacted_at) as date,
                SUM(CASE WHEN type IN ('payment','income_adjustment') THEN amount ELSE 0 END) as income,
                SUM(CASE WHEN type IN ('expense','payroll','asset_deduction','payout_share') THEN amount ELSE 0 END) as expense,
                SUM(CASE WHEN type IN ('payment','income_adjustment') THEN amount WHEN type IN ('transfer_in','transfer_out') THEN 0 ELSE -amount END) as net_change")
            ->groupByRaw('DATE(transacted_at)')
            ->orderBy('date')
            ->get()
            ->keyBy('date');

        $result  = [];
        $balance = $openingBalance;
        for ($i = $days - 1; $i >= 0; $i--) {
            $date    = Carbon::today()->subDays($i)->toDateString();
            $row     = $rows->get($date);
            if ($row) {
                $balance = round($balance + (float) $row->net_change, 2);
            }
            $result[] = [
                'date'    => $date,
                'income'  => $row ? round((float) $row->income,  2) : 0.0,
                'expense' => $row ? round((float) $row->expense, 2) : 0.0,
                'balance' => $balance,
            ];
        }

        return response()->json($result);
    }

    public function store(Request $request): JsonResponse {
        if (! auth()->user()?->hasAnyRole('admin', 'auditor')) abort(403);
        if ($request->input('type') === 'internal_transfer') {
            return $this->storeInternalTransfer($request);
        }

        \Log::info('💾 POST /financial-transactions received', ['transacted_at_raw' => $request->input('transacted_at')]);

        $data = $request->validate([
            'type'               => 'required|in:expense,income_adjustment,asset_deduction',
            'amount'             => 'required|numeric|min:0.01',
            'description'        => 'required|string|max:255',
            'notes'              => 'nullable|string',
            'transacted_at'      => 'nullable|date_format:Y-m-d\\TH:i',
            'payment_tender_id'  => 'nullable|exists:payment_tenders,id',
            'client_id'          => 'nullable|uuid',
        ]);

        if (! empty($data['client_id'])) {
            $existing = FinancialTransaction::where('client_id', $data['client_id'])->first();
            if ($existing) {
                return response()->json($existing->load(['tender', 'user']), 200);
            }
        }

        \Log::info('💾 After validation', ['transacted_at' => $data['transacted_at'] ?? 'null', 'now' => now()->toDateTimeString()]);

        $tx = FinancialTransaction::create([
            'type'               => $data['type'],
            'amount'             => $data['amount'],
            'description'        => $data['description'],
            'notes'              => $data['notes'] ?? null,
            'user_id'            => auth()->id(),
            'transacted_at'      => $data['transacted_at'] ?? now(),
            'payment_tender_id'  => $data['payment_tender_id'] ?? null,
            'client_id'          => $data['client_id'] ?? null,
        ]);
        \Log::info('💾 Created transaction', ['id' => $tx->id, 'transacted_at' => $tx->transacted_at->toDateTimeString()]);
        return response()->json($tx, 201);
    }

    private function storeInternalTransfer(Request $request): JsonResponse
    {
        abort_unless($request->user()?->hasRole('admin'), 403);

        $data = $request->validate([
            'amount' => 'required|numeric|decimal:0,2|min:0.01|max:9999999999.99',
            'description' => 'required|string|max:255',
            'notes' => 'nullable|string|max:2000',
            'transacted_at' => 'required|date_format:Y-m-d\\TH:i|before_or_equal:now',
            'payment_tender_id' => 'required|integer|exists:payment_tenders,id',
            'destination_tender_id' => 'required|integer|different:payment_tender_id|exists:payment_tenders,id',
            'client_id' => 'required|uuid',
        ]);

        return DB::transaction(function () use ($data, $request) {
            $from = (int) $data['payment_tender_id'];
            $to = (int) $data['destination_tender_id'];
            $tenders = PaymentTender::query()->whereIn('id', [$from, $to])->orderBy('id')->lockForUpdate()->get();
            $group = strtolower($data['client_id']);
            $existing = FinancialTransaction::query()->where('transfer_id', $group)->get()->keyBy('type');
            $amount = number_format((float) $data['amount'], 2, '.', '');

            if ($existing->isNotEmpty()) {
                $out = $existing->get('transfer_out');
                $in = $existing->get('transfer_in');
                abort_unless($out && $in
                    && (int) $out->user_id === (int) $request->user()->id
                    && (int) $out->payment_tender_id === $from
                    && (int) $in->payment_tender_id === $to
                    && $out->amount === $amount
                    && $out->description === $data['description']
                    && $out->notes === ($data['notes'] ?? null)
                    && $out->transacted_at->format('Y-m-d\TH:i') === $data['transacted_at'],
                    409, 'This transfer reference has already been used.');

                return response()->json(['transfer_id' => $group, 'entries' => [$out, $in]]);
            }

            if ($tenders->count() !== 2 || $tenders->contains(fn ($tender) => ! $tender->is_active)) {
                throw ValidationException::withMessages(['destination_tender_id' => 'Choose two different active tenders.']);
            }

            $base = [
                'transfer_id' => $group,
                'amount' => $amount,
                'description' => $data['description'],
                'notes' => $data['notes'] ?? null,
                'transacted_at' => $data['transacted_at'],
                'user_id' => $request->user()->id,
            ];
            $out = FinancialTransaction::create($base + ['type' => 'transfer_out', 'payment_tender_id' => $from]);
            $in = FinancialTransaction::create($base + ['type' => 'transfer_in', 'payment_tender_id' => $to]);

            return response()->json(['transfer_id' => $group, 'entries' => [$out, $in]], 201);
        }, 3);
    }

    public function update(Request $request, FinancialTransaction $financialTransaction): JsonResponse {
        if (! auth()->user()?->hasAnyRole('admin', 'auditor')) abort(403);

        if ($financialTransaction->type === 'order') {
            abort(422, 'Order records cannot be edited.');
        }

        abort_if($financialTransaction->isTransfer(), 422, 'Transfers cannot be edited or deleted one side at a time. Record a reverse transfer to correct one.');
        $this->guardDepositAdjustment($financialTransaction);

        $data = $request->validate([
            'type'              => 'sometimes|in:expense,income_adjustment,asset_deduction,payroll,payout_share',
            'amount'            => 'sometimes|numeric|min:0.01',
            'description'       => 'sometimes|string|max:255',
            'notes'             => 'nullable|string',
            'transacted_at'     => 'sometimes|date_format:Y-m-d\\TH:i',
            'payment_tender_id' => 'nullable|exists:payment_tenders,id',
        ]);

        $financialTransaction->fill($data)->save();

        return response()->json($financialTransaction->fresh()->load(['tender', 'user']));
    }

    public function destroy(FinancialTransaction $financialTransaction, OrderService $orderService): JsonResponse {
        $user = auth()->user();

        if (! $user?->hasAnyRole('admin', 'auditor')) abort(403);

        if (! $user?->hasRole('admin') && ! in_array($financialTransaction->type, ['expense', 'income_adjustment'])) {
            abort(422, 'Only manually created entries can be deleted.');
        }

        abort_if($financialTransaction->isTransfer(), 422, 'Transfers cannot be edited or deleted one side at a time. Record a reverse transfer to correct one.');
        $this->guardDepositAdjustment($financialTransaction);

        // Order and payment entries belong to an order: remove the order with all its entries
        $order = in_array($financialTransaction->type, ['order', 'payment']) ? $financialTransaction->order : null;

        if ($order) {
            $orderService->deleteOrder($order);
        } else {
            $financialTransaction->delete();
        }

        return response()->json(null, 204);
    }

    /** Approved deposit-control adjustments are locked: changing one would undo three admins' approval. */
    private function guardDepositAdjustment(FinancialTransaction $financialTransaction): void {
        abort_if(
            \App\Models\DepositAdjustment::where('financial_transaction_id', $financialTransaction->id)->exists(),
            422,
            'This entry is an approved deposit-control adjustment and cannot be edited or deleted here.'
        );
    }

    private function checkReports(): void {
        if (! auth()->user()?->hasAnyRole('admin') && ! auth()->user()?->hasPermissionTo('view reports')) {
            abort(403);
        }
    }
}
