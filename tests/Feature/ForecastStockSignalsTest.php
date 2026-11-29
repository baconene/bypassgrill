<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Ingredient;
use App\Models\Order;
use App\Models\Product;
use App\Models\Recipe;
use App\Models\User;
use App\Services\ProductionDemandModel;
use App\Services\StockSignals;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ForecastStockSignalsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
    }

    /** Fri–Sun for 16 weeks, sliding from about ₱18,000 to ₱12,000 a day, Saturdays busiest. */
    private function decliningHistory(): array
    {
        $days = [];
        for ($week = 0; $week < 16; $week++) {
            foreach ([5 => 0.9, 6 => 1.15, 7 => 0.95] as $weekday => $share) {
                $date = CarbonImmutable::parse('2026-06-05')->addWeeks($week)->addDays($weekday - 5)->toDateString();
                $days[$date] = [
                    'date' => $date, 'weekday' => $weekday, 'rainy' => null, 'near_payday' => false, 'special' => null,
                    'net_sales' => round((18000 - 400 * $week) * $share + ($week % 2 ? 500 : -500), 2),
                ];
            }
        }

        return $days;
    }

    public function test_recency_model_follows_a_falling_trend_better_than_the_weekday_average(): void
    {
        $model = app(ProductionDemandModel::class);
        $history = $this->decliningHistory();

        $validation = $model->validate($history);
        $this->assertLessThan($validation['weekday_mae'] * 0.8, $validation['recency_mae']);
        $this->assertLessThanOrEqual($validation['level_mae'], $validation['recency_mae']);
        $this->assertFalse($validation['recency']['skip_sold_out'], 'No sold-out days, so none are skipped');

        // Next Saturday: the weekday average sits near the old ₱18,000 level; the recency forecast near today's
        $saturdays = array_filter($history, fn ($day) => $day['weekday'] === 6);
        $average = array_sum(array_column($saturdays, 'net_sales')) / count($saturdays);
        $recent = $model->recencyEstimate($history, 6, '2026-09-26', 14);
        $current = (18000 - 400 * 16) * 1.15; // where Saturdays have got to
        $this->assertLessThan(abs($average - $current) / 2, abs($recent - $current));
    }

    public function test_tuner_leaves_out_sold_out_days_when_that_lowers_the_error(): void
    {
        $model = app(ProductionDemandModel::class);
        $history = [];
        for ($week = 0; $week < 16; $week++) {
            foreach ([5, 6, 7] as $weekday) {
                $date = CarbonImmutable::parse('2026-06-05')->addWeeks($week)->addDays($weekday - 5)->toDateString();
                // A steady ₱15,000 store whose stock ran out every third Saturday, capping that night at ₱6,000
                $soldOut = $weekday === 6 && $week % 3 === 1;
                $history[$date] = [
                    'date' => $date, 'weekday' => $weekday, 'rainy' => null, 'near_payday' => false, 'special' => null,
                    'sold_out' => $soldOut, 'net_sales' => $soldOut ? 6000 : 15000 + ($week % 2 ? 300 : -300),
                ];
            }
        }

        $validation = $model->validate($history);
        $this->assertSame(5, $validation['sold_out_days']);
        $this->assertTrue($validation['recency']['skip_sold_out']);
        $this->assertEqualsWithDelta(15000, $model->recencyEstimate($history, 6, '2026-09-26', 28, true), 400);
        $this->assertLessThan(14000, $model->recencyEstimate($history, 6, '2026-09-26', 28, false));
    }

    private function product(string $name): Product
    {
        $category = Category::firstOrCreate(['slug' => 'grill'], ['name' => 'Grill']);

        return Product::create(['name' => $name, 'category_id' => $category->id, 'price' => 100, 'is_active' => true]);
    }

    private function ingredient(string $name, float $onHand, string $type = 'ingredient', float $cost = 10): Ingredient
    {
        return Ingredient::create([
            'name' => $name, 'item_type' => $type, 'unit' => 'pc', 'current_quantity' => $onHand,
            'min_quantity' => 0, 'cost_per_unit' => $cost, 'track_inventory' => true, 'is_active' => true,
        ]);
    }

    private function move(Ingredient $ingredient, string $at, string $type, float $newQuantity, bool $sale = true): void
    {
        DB::table('inventory_transactions')->insert([
            'ingredient_id' => $ingredient->id, 'type' => $type, 'quantity' => 1, 'old_quantity' => $newQuantity + 1,
            'new_quantity' => $newQuantity, 'order_id' => null, 'created_at' => $at, 'updated_at' => $at,
            'reference' => $sale ? 'order_x' : null,
        ]);
        if ($sale) {
            // The sold-out check needs a real order behind a sale deduction
            $order = new Order(['user_id' => $this->user->id, 'status' => 'completed', 'payment_status' => 'paid']);
            $order->save();
            DB::table('inventory_transactions')->where('ingredient_id', $ingredient->id)->where('created_at', $at)->update(['order_id' => $order->id]);
        }
    }

    public function test_sold_out_days_need_a_sale_to_run_stock_out_with_service_time_left(): void
    {
        $ribs = $this->product('Ribs');
        $sausage = $this->product('Sausage');
        $pork = $this->ingredient('Pork ribs', 0);
        $links = $this->ingredient('Sausage links', 0);
        Recipe::create(['product_id' => $ribs->id, 'ingredient_id' => $pork->id, 'quantity' => 1, 'unit' => 'pc']);
        Recipe::create(['product_id' => $sausage->id, 'ingredient_id' => $links->id, 'quantity' => 2, 'unit' => 'pc']);

        $this->move($pork, '2026-11-20 18:30:00', 'stock_out', 0.5);           // ran out at 6:30 pm, never restocked
        $this->move($links, '2026-11-21 21:40:00', 'stock_out', 1);            // ran out 20 minutes before closing
        $this->move($pork, '2026-11-22 17:00:00', 'stock_out', 0);             // ran out, then restocked
        $this->move($pork, '2026-11-22 17:30:00', 'stock_in', 20, sale: false);
        $this->move($links, '2026-11-27 16:00:00', 'waste', 0, sale: false);   // thrown out, not sold out

        $soldOut = app(StockSignals::class)->soldOutDays(
            CarbonImmutable::parse('2026-11-01', 'Asia/Manila'), CarbonImmutable::parse('2026-11-29', 'Asia/Manila'));

        $this->assertSame(['2026-11-20' => [$ribs->id]], $soldOut);
    }

    public function test_stock_cover_counts_earlier_dates_first_and_splits_buy_from_make(): void
    {
        $ribs = $this->product('Ribs');
        $pork = $this->ingredient('Pork ribs', 30, cost: 50);
        $sauce = $this->ingredient('BBQ sauce batch', 4, 'food', cost: 20);
        Recipe::create(['product_id' => $ribs->id, 'ingredient_id' => $pork->id, 'quantity' => 1, 'unit' => 'pc']);
        Recipe::create(['product_id' => $ribs->id, 'ingredient_id' => $sauce->id, 'quantity' => 0.1, 'unit' => 'pc']);

        $cover = app(StockSignals::class)->stockCover([
            ['date' => '2026-12-04', 'products' => [['id' => $ribs->id, 'name' => 'Ribs', 'suggested' => 20, 'busy' => 25]]],
            ['date' => '2026-12-05', 'products' => [['id' => $ribs->id, 'name' => 'Ribs', 'suggested' => 25, 'busy' => 30]]],
        ]);

        // Friday fits in stock
        $this->assertSame([], $cover['2026-12-04']['short']);
        $this->assertSame([], $cover['2026-12-04']['limited']);
        // Saturday: 45 ribs and 4.5 sauce needed by then, against 30 and 4
        $short = collect($cover['2026-12-05']['short'])->keyBy('name');
        $this->assertEquals(15, $short['Pork ribs']['short']);
        $this->assertSame('buy', $short['Pork ribs']['action']);
        $this->assertEqualsWithDelta(0.5, $short['BBQ sauce batch']['short'], 0.001);
        $this->assertSame('make', $short['BBQ sauce batch']['action']);
        $this->assertEquals(760, $cover['2026-12-05']['cost_to_cover']);
        $this->assertSame([['id' => $ribs->id, 'name' => 'Ribs', 'suggested' => 25, 'can_make' => 10]], $cover['2026-12-05']['limited']);
    }

    public function test_economics_give_food_cost_expenses_and_break_even(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-29 10:00', 'Asia/Manila'));
        foreach (['2026-11-20', '2026-11-21', '2026-11-22', '2026-11-27'] as $day) {
            DB::table('financial_transactions')->insert(['user_id' => $this->user->id, 'type' => 'payment', 'amount' => 15000, 'description' => 'Sale', 'transacted_at' => $day.' 18:00:00', 'created_at' => now(), 'updated_at' => now()]);
        }
        $expense = fn (string $type, float $amount, string $description) => DB::table('financial_transactions')->insert([
            'user_id' => $this->user->id, 'type' => $type, 'amount' => $amount, 'description' => $description, 'transacted_at' => '2026-11-24 09:00:00', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $expense('expense', 6000, 'Electricity');
        $expense('payroll', 10000, 'Weekly payroll');
        $expense('expense', 9000, 'Inventory Stock In: pork');          // stock, not an operating expense
        $expense('expense', 99999, 'Rent');
        DB::table('financial_transactions')->where('description', 'Rent')->update(['transacted_at' => '2026-10-01 09:00:00']); // outside 28 days

        $signals = app(StockSignals::class);
        // No COGS ledger yet: purchases stand in for food cost
        $economics = $signals->economics(CarbonImmutable::now('Asia/Manila'));
        $this->assertSame('purchases', $economics['food_cost_source']);
        $this->assertEquals(15.0, $economics['food_cost_pct']);
        $this->assertEquals(16000, $economics['operating_expenses']);
        $this->assertEquals(4000, $economics['expenses_per_service_day']);

        DB::table('inventory_cost_entries')->insert([
            ['kind' => 'consumption', 'source' => 'ingredient', 'quantity' => 1, 'unit_cost' => 21000, 'total_cost' => 21000, 'recognized_at' => '2026-11-21 19:00:00', 'created_at' => now(), 'updated_at' => now()],
            ['kind' => 'consumption_reversal', 'source' => 'ingredient', 'quantity' => 1, 'unit_cost' => 3000, 'total_cost' => 3000, 'recognized_at' => '2026-11-21 20:00:00', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $economics = $signals->economics(CarbonImmutable::now('Asia/Manila'));
        $this->assertSame('cogs_ledger', $economics['food_cost_source']);
        $this->assertEquals(30.0, $economics['food_cost_pct']);
        $this->assertEquals(5714.29, $economics['break_even']);   // 4,000 ÷ (1 − 0.30)

        $money = StockSignals::dayMoney(5000, $economics);
        $this->assertEquals(1500, $money['food_cost']);
        $this->assertEquals(-500, $money['after_expenses']);
        $this->assertTrue($money['below_break_even']);
    }
}
