<?php

namespace Tests\Feature;

use App\Models\AccountingSetting;
use App\Models\Bill;
use App\Models\BillInstallment;
use App\Models\PaymentTender;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class BillsBulkPayTest extends TestCase
{
    use RefreshDatabase;

    private int $tender;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('x', 32))]);
        // Period with start day 21: Jan 21 – Feb 20, 2027
        $this->travelTo(CarbonImmutable::parse('2027-02-01 12:00:00', 'Asia/Manila'));
        AccountingSetting::getSetting()->update(['period_start_day' => 21]);
        Role::findOrCreate('admin', 'web');
        $user = User::factory()->create();
        $user->assignRole('admin');
        $this->actingAs($user);
        $this->tender = PaymentTender::create(['name' => 'Bulk tender', 'is_active' => true])->id;
        Bill::query()->delete();
    }

    private function plan(): array
    {
        return $this->postJson('/api/v1/bills', [
            'name' => 'Oven plan', 'amount' => 300, 'frequency' => 'monthly',
            'due_date' => '2027-01-25', 'is_installment' => true, 'installment_count' => 3,
        ])->assertCreated()->json('data');
    }

    public function test_payable_lists_overdue_and_this_period_occurrences_only(): void
    {
        Bill::create(['name' => 'Rent', 'amount' => 1000, 'frequency' => 'monthly', 'due_date' => '2027-01-15']);
        Bill::create(['name' => 'Water', 'amount' => 50, 'frequency' => 'weekly', 'due_date' => '2027-02-10']);
        Bill::create(['name' => 'Insurance', 'amount' => 900, 'frequency' => 'annual', 'due_date' => '2027-06-01']);
        Bill::create(['name' => 'Old', 'amount' => 10, 'frequency' => 'monthly', 'due_date' => '2027-01-15', 'is_active' => false]);
        $this->plan();

        $res = $this->getJson('/api/v1/bills/payable')->assertOk();

        $res->assertJsonPath('period', ['start' => '2027-01-21', 'end' => '2027-02-20']);
        $rows = collect($res->json('items'))->map(fn ($i) => $i['name'].' '.$i['due_date'])->all();
        // Rent Jan 15 is overdue; its Feb 15 occurrence is also due this period. Only plan installment 1 falls due.
        $this->assertSame([
            'Rent 2027-01-15', 'Oven plan 2027-01-25', 'Water 2027-02-10', 'Rent 2027-02-15', 'Water 2027-02-17',
        ], $rows);
        $this->assertTrue($res->json('items.0.overdue'));
        $this->assertTrue($res->json('items.0.before_period'));
        $this->assertFalse($res->json('items.3.overdue'));
        $this->assertEquals(1000 + 100 + 50 + 1000 + 50, $res->json('total'));
    }

    public function test_bulk_pay_records_each_bill_with_one_tender_and_advances_due_dates(): void
    {
        $rent = Bill::create(['name' => 'Rent', 'amount' => 1000, 'frequency' => 'monthly', 'due_date' => '2027-01-15']);
        $permit = Bill::create(['name' => 'Permit', 'amount' => 250, 'frequency' => 'one_time', 'due_date' => '2027-02-05']);
        $plan = $this->plan();
        $installment = $plan['installments'][0]['id'];

        $this->postJson('/api/v1/bills/pay-bulk', [
            'payment_tender_id' => $this->tender,
            'items' => [
                // Out of order on purpose: the later Rent occurrence must still be paid after the earlier one
                ['bill_id' => $rent->id, 'due_date' => '2027-02-15'],
                ['bill_id' => $permit->id, 'due_date' => '2027-02-05'],
                ['bill_id' => $plan['id'], 'installment_id' => $installment],
                ['bill_id' => $rent->id, 'due_date' => '2027-01-15'],
            ],
        ])->assertOk()->assertJson(['paid' => 4, 'total' => 2350]);

        $this->assertSame('2027-03-15', $rent->fresh()->due_date->toDateString());
        $this->assertFalse($permit->fresh()->is_active);
        $this->assertNotNull(BillInstallment::find($installment)->paid_at);
        $this->assertDatabaseCount('financial_transactions', 4);
        $this->assertDatabaseCount('bill_payments', 3);
        $this->assertDatabaseMissing('financial_transactions', ['payment_tender_id' => null]);
        $this->assertSame(
            ['2027-01-15', '2027-02-15'],
            \DB::table('bill_payments')->where('bill_id', $rent->id)->orderBy('due_date')->pluck('due_date')->all(),
        );
    }

    public function test_bulk_pay_is_all_or_nothing_when_an_item_is_stale(): void
    {
        $rent = Bill::create(['name' => 'Rent', 'amount' => 1000, 'frequency' => 'monthly', 'due_date' => '2027-01-15']);
        $water = Bill::create(['name' => 'Water', 'amount' => 50, 'frequency' => 'monthly', 'due_date' => '2027-02-10']);

        // Skipping Rent's Jan 15 occurrence: Feb 15 is not its current due date
        $this->postJson('/api/v1/bills/pay-bulk', [
            'payment_tender_id' => $this->tender,
            'items' => [
                ['bill_id' => $water->id, 'due_date' => '2027-02-10'],
                ['bill_id' => $rent->id, 'due_date' => '2027-02-15'],
            ],
        ])->assertStatus(409);

        $this->assertDatabaseCount('financial_transactions', 0);
        $this->assertDatabaseCount('bill_payments', 0);
        $this->assertSame('2027-02-10', $water->fresh()->due_date->toDateString());

        $plan = $this->plan();
        $installment = $plan['installments'][0]['id'];
        $this->postJson("/api/v1/bills/{$plan['id']}/installments/$installment/pay", ['payment_tender_id' => $this->tender])->assertOk();
        $this->postJson('/api/v1/bills/pay-bulk', [
            'payment_tender_id' => $this->tender,
            'items' => [
                ['bill_id' => $water->id, 'due_date' => '2027-02-10'],
                ['bill_id' => $plan['id'], 'installment_id' => $installment],
            ],
        ])->assertStatus(409);
        $this->assertSame('2027-02-10', $water->fresh()->due_date->toDateString());
    }

    public function test_bulk_pay_validates_tender_items_and_role(): void
    {
        $rent = Bill::create(['name' => 'Rent', 'amount' => 1000, 'frequency' => 'monthly', 'due_date' => '2027-01-15']);
        $inactive = PaymentTender::create(['name' => 'Old tender', 'is_active' => false]);
        $item = ['bill_id' => $rent->id, 'due_date' => '2027-01-15'];

        $this->postJson('/api/v1/bills/pay-bulk', ['items' => [$item]])->assertJsonValidationErrors('payment_tender_id');
        $this->postJson('/api/v1/bills/pay-bulk', ['payment_tender_id' => $inactive->id, 'items' => [$item]])->assertJsonValidationErrors('payment_tender_id');
        $this->postJson('/api/v1/bills/pay-bulk', ['payment_tender_id' => $this->tender, 'items' => []])->assertJsonValidationErrors('items');
        $this->postJson('/api/v1/bills/pay-bulk', ['payment_tender_id' => $this->tender, 'items' => [$item, $item]])->assertJsonValidationErrors('items');
        $this->postJson('/api/v1/bills/pay-bulk', ['payment_tender_id' => $this->tender, 'items' => [['bill_id' => $rent->id]]])->assertJsonValidationErrors('items.0.due_date');
        $this->assertDatabaseCount('financial_transactions', 0);

        $this->actingAs(User::factory()->create());
        $this->getJson('/api/v1/bills/payable')->assertForbidden();
        $this->postJson('/api/v1/bills/pay-bulk', ['payment_tender_id' => $this->tender, 'items' => [$item]])->assertForbidden();
    }
}
