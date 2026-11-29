<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What stock movements and spending say about production output.
 *
 * - Sold-out days: a recipe ingredient ran below one serving with service time left and was not restocked that
 *   day. Orders for those products are refused at the till (InventoryService::checkAvailability), so that day's
 *   sales show what stock allowed, not what customers wanted. The forecast can leave such days out of training.
 * - Stock cover: what the suggested prep needs from each tracked ingredient against what is on hand, in order of
 *   service date, so it shows what to buy (bought items) or make (Food items) before each day.
 * - Economics: recent food cost and operating expenses per service day, giving a break-even sales figure and the
 *   expected food cost and margin of each forecast.
 */
class StockSignals
{
    /** Days of recent history used for food cost and expenses */
    public const ECONOMICS_DAYS = 28;

    /** Running out within this many hours of closing is normal end-of-night sell-through, not a lost-sales day. */
    private const LATE_HOURS = 1;

    /**
     * Service dates on which a product sold out, with the products affected.
     *
     * @return array<string, list<int>> date => product ids
     */
    public function soldOutDays(CarbonImmutable $from, CarbonImmutable $until): array
    {
        $lines = DB::table('recipes')->whereNotNull('product_id')->where('quantity', '>', 0)
            ->get(['product_id', 'ingredient_id', 'quantity']);
        if ($lines->isEmpty()) {
            return [];
        }
        // One serving: the smallest amount any product needs, so below it nothing using the item can be sold
        $serving = $lines->groupBy('ingredient_id')->map(fn ($group) => (float) $group->min('quantity'));
        $products = $lines->groupBy('ingredient_id')->map(fn ($group) => $group->pluck('product_id')->map(fn ($id) => (int) $id)->unique()->values()->all());

        $moves = DB::table('inventory_transactions as t')
            ->join('ingredients as g', 'g.id', '=', 't.ingredient_id')
            ->where('g.track_inventory', true)
            ->whereIn('t.ingredient_id', $serving->keys()->all())
            ->where('t.created_at', '>=', $from->toDateTimeString())
            ->where('t.created_at', '<', $until->toDateTimeString())
            ->orderBy('t.created_at')->orderBy('t.id')
            ->get(['t.ingredient_id', 't.type', 't.new_quantity', 't.order_id', 't.created_at']);

        $cutoff = sprintf('%02d:00:00', max(0, (int) config('services.store_weather.closes_hour', 22) - self::LATE_HOURS));
        $state = [];
        foreach ($moves as $move) {
            $day = substr((string) $move->created_at, 0, 10);
            $time = substr((string) $move->created_at, 11, 8);
            $key = $day.'|'.$move->ingredient_id;
            $below = (float) $move->new_quantity < $serving[$move->ingredient_id];
            if ($move->order_id !== null && $move->type === 'stock_out' && $below) {
                // Run down by a sale; only counts if service time was left
                $state[$key] = $time < $cutoff;
            } elseif (!$below) {
                unset($state[$key]);
            }
        }

        $soldOut = [];
        foreach ($state as $key => $early) {
            if ($early) {
                [$day, $ingredient] = explode('|', $key);
                $soldOut[$day] = array_values(array_unique(array_merge($soldOut[$day] ?? [], $products[(int) $ingredient] ?? [])));
            }
        }
        ksort($soldOut);

        return $soldOut;
    }

    /**
     * What each day's suggested prep takes from stock, cumulatively in date order with no restocks assumed.
     * A shortfall on a Food item means make more of it; on anything else, buy it.
     *
     * @param  list<array{date: string, products: list<array{id: int, suggested: int, busy: int}>}>  $days
     * @return array<string, array{short: list<array>, cost_to_cover: float, limited: list<array>}>
     */
    public function stockCover(array $days): array
    {
        $ids = collect($days)->flatMap(fn ($day) => array_column($day['products'], 'id'))->unique()->values()->all();
        if ($ids === []) {
            return [];
        }
        $recipes = DB::table('recipes as r')->join('ingredients as g', 'g.id', '=', 'r.ingredient_id')
            ->whereIn('r.product_id', $ids)->whereNull('g.deleted_at')->where('g.track_inventory', true)->where('r.quantity', '>', 0)
            ->get(['r.product_id', 'r.ingredient_id', 'r.quantity', 'g.name', 'g.unit', 'g.item_type', 'g.current_quantity', 'g.cost_per_unit'])
            ->groupBy('product_id');

        $used = [];
        $cover = [];
        foreach ($days as $day) {
            $limited = [];
            foreach ($day['products'] as $product) {
                $canMake = null;
                foreach ($recipes->get($product['id'], collect()) as $line) {
                    $left = max(0.0, (float) $line->current_quantity - ($used[$line->ingredient_id] ?? 0.0));
                    $canMake = min($canMake ?? PHP_INT_MAX, (int) floor($left / (float) $line->quantity));
                    $used[$line->ingredient_id] = ($used[$line->ingredient_id] ?? 0.0) + (float) $line->quantity * $product['suggested'];
                }
                if ($canMake !== null && $canMake < $product['suggested']) {
                    $limited[] = ['id' => $product['id'], 'name' => $product['name'] ?? null, 'suggested' => $product['suggested'], 'can_make' => $canMake];
                }
            }

            $short = [];
            $cost = 0.0;
            foreach ($recipes->flatten(1)->unique('ingredient_id') as $line) {
                $gap = round(($used[$line->ingredient_id] ?? 0.0) - (float) $line->current_quantity, 3);
                if ($gap > 0) {
                    $lineCost = round($gap * (float) $line->cost_per_unit, 2);
                    $cost += $lineCost;
                    $short[] = [
                        'id' => (int) $line->ingredient_id, 'name' => $line->name, 'unit' => $line->unit,
                        'on_hand' => round((float) $line->current_quantity, 3),
                        'needed' => round($used[$line->ingredient_id], 3),
                        'short' => $gap,
                        'action' => $line->item_type === 'food' ? 'make' : 'buy',
                        'cost' => $lineCost,
                    ];
                }
            }
            usort($short, fn ($a, $b) => $b['cost'] <=> $a['cost'] ?: strcmp($a['name'], $b['name']));
            $cover[$day['date']] = ['short' => $short, 'cost_to_cover' => round($cost, 2), 'limited' => $limited];
        }

        return $cover;
    }

    /**
     * Recent food cost and operating expenses. Food cost comes from the COGS ledger (stock consumed by orders);
     * when that has no entries yet, inventory purchases stand in for it. Operating expenses are expenses and
     * payroll that are not inventory purchases, spread over the service dates that had sales.
     */
    public function economics(CarbonImmutable $today): array
    {
        $from = $today->subDays(self::ECONOMICS_DAYS)->startOfDay();
        $until = $today->startOfDay();
        $sales = DB::table('financial_transactions')->where('type', 'payment')
            ->where('transacted_at', '>=', $from)->where('transacted_at', '<', $until)
            ->selectRaw('DATE(transacted_at) as day, SUM(amount) as net, SUM(CASE WHEN amount > 0 THEN 1 ELSE 0 END) as receipts')
            ->groupByRaw('DATE(transacted_at)')->get();
        $serviceDays = $sales->where('receipts', '>', 0)->count();
        $netSales = (float) $sales->sum('net');

        $consumed = (float) DB::table('inventory_cost_entries')->where('kind', 'consumption')
            ->where('recognized_at', '>=', $from)->where('recognized_at', '<', $until)->sum('total_cost');
        $reversed = (float) DB::table('inventory_cost_entries')->where('kind', 'consumption_reversal')
            ->where('recognized_at', '>=', $from)->where('recognized_at', '<', $until)->sum('total_cost');
        $expenses = fn () => DB::table('financial_transactions')->where('transacted_at', '>=', $from)->where('transacted_at', '<', $until);
        $purchases = (float) $expenses()->where('type', 'expense')->where(fn ($q) => ReportService::whereInventoryPurchase($q))->sum('amount');
        $operating = (float) $expenses()->where(fn ($q) => $q->where('type', 'payroll')
            ->orWhere(fn ($q) => $q->where('type', 'expense')->whereNot(fn ($q) => ReportService::whereInventoryPurchase($q))))
            ->sum('amount');

        $foodCost = $consumed > 0 ? $consumed - abs($reversed) : $purchases;
        $foodCostRatio = $netSales > 0 && $foodCost > 0 ? min(0.95, $foodCost / $netSales) : null;
        $perDay = $serviceDays > 0 ? $operating / $serviceDays : null;

        return [
            'days' => self::ECONOMICS_DAYS,
            'service_days' => $serviceDays,
            'net_sales' => round($netSales, 2),
            'food_cost' => round($foodCost, 2),
            'food_cost_source' => $consumed > 0 ? 'cogs_ledger' : ($purchases > 0 ? 'purchases' : null),
            'food_cost_pct' => $foodCostRatio === null ? null : round($foodCostRatio * 100, 1),
            'operating_expenses' => round($operating, 2),
            'expenses_per_service_day' => $perDay === null ? null : round($perDay, 2),
            // Sales that cover food cost and the day's share of expenses
            'break_even' => $perDay === null || $foodCostRatio === null ? null : round($perDay / (1 - $foodCostRatio), 2),
        ];
    }

    /** Expected food cost, margin and profit after expenses for one forecast. */
    public static function dayMoney(?float $netSales, array $economics): ?array
    {
        if ($netSales === null || $economics['food_cost_pct'] === null) {
            return null;
        }
        $foodCost = round($netSales * $economics['food_cost_pct'] / 100, 2);
        $expenses = $economics['expenses_per_service_day'];

        return [
            'food_cost' => $foodCost,
            'gross_profit' => round($netSales - $foodCost, 2),
            'after_expenses' => $expenses === null ? null : round($netSales - $foodCost - $expenses, 2),
            'below_break_even' => $economics['break_even'] !== null && $netSales < $economics['break_even'],
        ];
    }
}
