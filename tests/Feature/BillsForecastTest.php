<?php

namespace Tests\Feature;

use App\Models\Bill;
use App\Models\BillInstallment;
use App\Models\PaymentTender;
use App\Models\User;
use App\Services\BillSchedule;
use Carbon\CarbonImmutable;
use Database\Seeders\ShopeeBillsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class BillsForecastTest extends TestCase
{
    use RefreshDatabase;

    private array $tender;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('x', 32))]);
        $this->travelTo(CarbonImmutable::parse('2027-01-31 12:00:00', 'Asia/Manila'));
        Role::findOrCreate('admin', 'web');
        $user = User::factory()->create();
        $user->assignRole('admin');
        $this->actingAs($user);
        $this->tender = ['payment_tender_id' => PaymentTender::create(['name' => 'Bill test tender', 'is_active' => true])->id];
        Bill::query()->delete(); // isolate the imported records from each test fixture
    }

    private function createPlan(array $extra = []): array
    {
        return $this->postJson('/api/v1/bills', array_merge([
            'name' => 'Same product', 'amount' => 100, 'frequency' => 'monthly',
            'due_date' => '2027-01-31', 'is_installment' => true, 'installment_count' => 3,
        ], $extra))->assertCreated()->json('data');
    }

    public function test_payment_endpoints_require_an_active_tender_before_mutating_bills(): void
    {
        $bill = Bill::create(['name' => 'Tender test bill', 'amount' => 50, 'frequency' => 'one_time', 'due_date' => '2027-01-31']);
        $plan = $this->createPlan();
        $installment = $plan['installments'][0]['id'];
        $billPay = "/api/v1/bills/{$bill->id}/pay";
        $installmentPay = "/api/v1/bills/{$plan['id']}/installments/$installment/pay";
        $inactive = PaymentTender::create(['name' => 'Archived tender', 'is_active' => false]);
        $gcash = PaymentTender::create(['name' => 'Bill test wallet', 'is_active' => true]);

        foreach ([$billPay, $installmentPay] as $url) {
            foreach ([[], ['payment_tender_id' => null], ['payment_tender_id' => $inactive->id], ['payment_tender_id' => 999999]] as $payload) {
                $this->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('payment_tender_id');
            }
        }

        $this->assertDatabaseCount('financial_transactions', 0);
        $this->assertDatabaseCount('bill_payments', 0);
        $this->assertTrue($bill->fresh()->is_active);
        $this->assertNull(BillInstallment::find($installment)->paid_at);

        $this->postJson($billPay, $this->tender)->assertOk()->assertJsonPath('data.is_active', false);
        $this->postJson($installmentPay, ['payment_tender_id' => $gcash->id])->assertOk();

        $this->assertDatabaseHas('financial_transactions', [
            'type' => 'expense', 'description' => 'Bill: Tender test bill', 'amount' => 50,
            'payment_tender_id' => $this->tender['payment_tender_id'],
        ]);
        $this->assertDatabaseHas('financial_transactions', [
            'id' => BillInstallment::find($installment)->financial_transaction_id,
            'type' => 'expense', 'amount' => 33.34, 'payment_tender_id' => $gcash->id,
        ]);
    }

    public function test_cent_exact_schedules_keep_month_end_and_purchase_identity(): void
    {
        $first = $this->createPlan();
        $second = $this->createPlan();
        $this->assertNotEquals($first['id'], $second['id']);
        $this->assertSame(['2027-01-31', '2027-02-28', '2027-03-31'], array_column($first['installments'], 'due_date'));
        $this->assertEquals(100, array_sum(array_column($first['installments'], 'amount')));
        $this->assertSame([33.34, 33.33, 33.33], array_column($first['installments'], 'amount'));
        $this->getJson('/api/v1/bills/dashboard?months=6')->assertOk()->assertJsonCount(6, 'entries')->assertJsonPath('end_date', '2027-06-30');
    }

    public function test_payment_history_wins_and_overdue_remains_outstanding(): void
    {
        $plan = $this->createPlan(['due_date' => '2026-12-31']);
        $id = $plan['id'];
        $inst = $plan['installments'][1]['id'];
        $this->postJson("/api/v1/bills/$id/installments/$inst/pay", $this->tender)->assertOk();
        $rows = $this->getJson('/api/v1/bills/dashboard?months=12')->assertOk()->json('entries');
        $this->assertNull($rows[0]['paid_at']);
        $this->assertSame('2026-12-31', $rows[0]['due_date']);
        $this->assertSame('2027-01-31', $rows[1]['paid_at']);
        $this->assertTrue($rows[1]['payment_date_known']);
        $this->assertEquals(66.67, collect($rows)->whereNull('paid_at')->sum('amount'));
        $this->postJson("/api/v1/bills/$id/installments/$inst/pay", $this->tender)->assertStatus(422);
        $this->assertDatabaseCount('financial_transactions', 1);
    }

    public function test_completed_installments_do_not_generate_future_renewals(): void
    {
        $plan = $this->createPlan();
        foreach ($plan['installments'] as $inst) {
            $this->postJson("/api/v1/bills/{$plan['id']}/installments/{$inst['id']}/pay", $this->tender)->assertOk();
        }
        $rows = $this->getJson('/api/v1/bills/dashboard?months=12')->assertOk()->json('entries');
        $this->assertCount(3, $rows);
        $this->assertCount(0, array_filter($rows, fn ($r) => ! $r['paid_at']));
        $this->assertFalse(Bill::find($plan['id'])->is_active);
    }

    public function test_recurring_payments_keep_due_history_and_anchor(): void
    {
        $bill = Bill::create(['name' => 'Rent', 'amount' => 50, 'frequency' => 'monthly', 'due_date' => '2027-01-31']);
        $this->postJson("/api/v1/bills/{$bill->id}/pay", $this->tender)->assertOk()->assertJsonPath('data.due_date', '2027-02-28');
        $this->putJson("/api/v1/bills/{$bill->id}", ['name' => 'Renamed rent', 'due_date' => '2027-02-28', 'frequency' => 'monthly'])->assertOk();
        $this->postJson("/api/v1/bills/{$bill->id}/pay", $this->tender)->assertOk()->assertJsonPath('data.due_date', '2027-03-31');
        $rows = $this->getJson('/api/v1/bills/dashboard?months=6')->json('entries');
        $this->assertSame(['2027-01-31', '2027-02-28', '2027-03-31', '2027-04-30', '2027-05-31', '2027-06-30'], array_column($rows, 'due_date'));
        $this->assertEquals(100, collect($rows)->whereNotNull('paid_at')->sum('amount'));
        $this->assertDatabaseCount('bill_payments', 2);
    }

    public function test_classification_and_bulk_category_rename_preserve_payment_history(): void
    {
        $plan = $this->createPlan();
        $id = $plan['id'];
        $inst = $plan['installments'][0]['id'];
        $this->postJson("/api/v1/bills/$id/installments/$inst/pay", $this->tender)->assertOk();
        $this->putJson("/api/v1/bills/$id", ['usage' => 'shared', 'business_percentage' => 37.5, 'is_estimated' => true])->assertOk();
        $this->postJson('/api/v1/bills/categories', ['name' => 'Equipment', 'bill_ids' => [$id]])->assertOk();
        $this->postJson('/api/v1/bills/categories', ['name' => 'Cooking equipment', 'previous_name' => 'Equipment'])->assertOk();
        $rows = $this->getJson('/api/v1/bills/dashboard')->assertOk()->json('entries');
        $this->assertSame('Cooking equipment', $rows[0]['category']);
        $this->assertSame('shared', $rows[0]['usage']);
        $this->assertEquals(37.5, $rows[0]['business_percentage']);
        $this->assertTrue($rows[0]['is_estimated']);
        $this->assertNotNull(BillInstallment::find($inst)->paid_at);
        $this->assertDatabaseCount('bill_installments', 3);
        $this->putJson("/api/v1/bills/$id", ['business_percentage' => 101])->assertUnprocessable();
        $this->putJson("/api/v1/bills/$id", ['amount' => 999])->assertUnprocessable();
    }

    public function test_unclassified_and_missing_cash_inputs_remain_explicit(): void
    {
        $this->createPlan();
        $this->getJson('/api/v1/bills/dashboard')->assertOk()->assertJsonPath('entries.0.usage', null)
            ->assertJsonPath('entries.0.category', 'Uncategorized')->assertJsonPath('cash_forecast', null)
            ->assertJsonPath('historical_forecasts', false)->assertJsonPath('timezone', 'Asia/Manila');
    }

    public function test_imported_positions_and_monthly_amounts_are_already_expanded(): void
    {
        (new ShopeeBillsSeeder)->run();
        $bills = Bill::with('installments')->get();
        foreach ($bills as $bill) {
            $this->assertEquals((float) $bill->amount, round($bill->installments->sum('amount'), 2));
            $next = $bill->installments->whereNull('paid_at')->first();
            $this->assertSame($next->installment_number - 1, $bill->installments->whereNotNull('paid_at')->count());
        }
        $fridge = $bills->firstWhere('installment_count', 12);
        $this->assertSame(8, $fridge->installments->whereNull('paid_at')->first()->installment_number);
        $this->assertEquals(1604.76, $fridge->installments->whereNull('paid_at')->first()->amount);
        $this->assertSame('2026-05-15', $fridge->installments->first()->due_date->toDateString());
        $this->assertSame('2027-04-15', $fridge->installments->last()->due_date->toDateString());
        $inst = $fridge->installments->last();
        $this->postJson("/api/v1/bills/{$fridge->id}/installments/{$inst->id}/pay", $this->tender)->assertOk();
        $row = collect((new BillSchedule)->report(12)['entries'])->firstWhere('installment_id', $inst->id);
        $this->assertNotNull($row['paid_at']);
        $this->assertTrue($row['payment_date_known']);
    }

    public function test_known_future_one_time_commitments_are_not_lost_outside_chart_horizon(): void
    {
        Bill::create(['name' => 'Planned equipment', 'amount' => 900, 'frequency' => 'one_time', 'due_date' => '2030-01-01']);
        $rows = $this->getJson('/api/v1/bills/dashboard?months=6')->assertOk()->json('entries');
        $this->assertCount(1, $rows);
        $this->assertSame('2030-01-01', $rows[0]['due_date']);
        $this->assertEquals(900, $rows[0]['amount']);
    }

    public function test_year_boundaries_leap_dates_and_authorization(): void
    {
        $anchor = CarbonImmutable::parse('2028-02-29');
        $this->assertSame('2029-02-28', BillSchedule::occurrence($anchor, 'annual', 1)->toDateString());
        $this->assertSame('2027-01-31', BillSchedule::occurrence(CarbonImmutable::parse('2026-12-31'), 'monthly', 1)->toDateString());
        $this->getJson('/api/v1/bills/dashboard?months=13')->assertUnprocessable();
        $this->actingAs(User::factory()->create())->getJson('/api/v1/bills/dashboard')->assertForbidden();
        $this->postJson('/api/v1/bills/categories', ['name' => 'Denied'])->assertForbidden();
    }
}
