<?php

namespace Tests\Feature;

use App\Models\AccountingSetting;
use App\Models\Bill;
use App\Models\Category;
use App\Models\DepositControl;
use App\Models\FinancialTransaction;
use App\Models\PaymentTender;
use App\Models\Product;
use App\Models\User;
use App\Services\DepositGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DepositGateTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private PaymentTender $cash;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('x', 32))]);
        Role::findOrCreate('admin', 'web');
        Role::findOrCreate('cashier', 'web');
        Permission::findOrCreate('process payments', 'web');
        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
        $this->admin->givePermissionTo('process payments');
        $this->actingAs($this->admin);
        $this->cash = PaymentTender::create(['name' => 'Cash', 'is_active' => true]);
    }

    private function requireGate(bool $on = true): void
    {
        AccountingSetting::getSetting()->update(['require_open_deposit_control' => $on]);
    }

    private function expense(): TestResponse
    {
        return $this->postJson('/api/v1/financial-transactions', [
            'type' => 'expense', 'amount' => 120, 'description' => 'Ice', 'payment_tender_id' => $this->cash->id,
        ]);
    }

    private function order(): TestResponse
    {
        $category = Category::firstOrCreate(['slug' => 'grill'], ['name' => 'Grill']);
        $product = Product::firstOrCreate(['name' => 'Ribs'], ['category_id' => $category->id, 'price' => 100, 'is_active' => true]);

        return $this->postJson('/api/v1/orders', ['order_type' => 'takeout', 'items' => [['product_id' => $product->id, 'quantity' => 1]]]);
    }

    public function test_the_gate_is_off_by_default(): void
    {
        $this->assertFalse(AccountingSetting::requiresOpenDepositControl());
        $this->expense()->assertCreated();
        $this->order()->assertCreated();
    }

    public function test_with_the_gate_on_nothing_is_recorded_without_an_open_shift(): void
    {
        $this->requireGate();

        $this->expense()->assertStatus(423)->assertJsonPath('message', DepositGate::MESSAGE);
        $this->order()->assertStatus(423);
        $bill = Bill::create(['name' => 'Rent', 'amount' => 1000, 'frequency' => 'monthly', 'due_date' => now()->toDateString()]);
        $this->postJson("/api/v1/bills/{$bill->id}/pay", ['payment_tender_id' => $this->cash->id])->assertStatus(423);
        $this->postJson('/api/v1/bills/pay-bulk', [
            'payment_tender_id' => $this->cash->id,
            'items' => [['bill_id' => $bill->id, 'due_date' => now()->toDateString()]],
        ])->assertStatus(423);

        // Nothing half-done: no ledger rows, no order, the bill still due
        $this->assertDatabaseCount('financial_transactions', 0);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('bill_payments', 0);
        $this->assertSame(now()->toDateString(), $bill->fresh()->due_date->toDateString());
    }

    public function test_an_open_shift_lets_transactions_through_until_its_closing_snapshot(): void
    {
        $this->requireGate();
        $this->postJson('/api/v1/deposit-controls', ['opening_cash' => 500])->assertCreated();
        $shift = DepositControl::latest('id')->firstOrFail();

        $this->assertTrue(DepositGate::isOpen());
        $this->expense()->assertCreated();
        $this->order()->assertCreated();

        // Once the closing balances are captured the shift is being counted, so the books are frozen
        $this->postJson("/api/v1/deposit-controls/{$shift->id}/close")->assertOk();
        $this->assertFalse(DepositGate::isOpen());
        $this->expense()->assertStatus(423);

        // Turning the setting off lifts the gate again
        $this->requireGate(false);
        $this->expense()->assertCreated();
    }

    public function test_deposit_control_adjustments_can_be_posted_between_shifts(): void
    {
        $this->requireGate();
        $called = DepositGate::bypass(fn () => FinancialTransaction::create([
            'type' => 'expense', 'amount' => 50, 'description' => 'Deposit reconciliation', 'user_id' => $this->admin->id,
            'payment_tender_id' => $this->cash->id, 'transacted_at' => now(),
        ]));
        $this->assertNotNull($called->id);

        // The bypass is scoped: the next entry is gated again
        $this->expense()->assertStatus(423);
    }

    public function test_only_admins_change_the_setting(): void
    {
        $this->post('/settings/accounting', ['period_start_day' => 21, 'require_open_deposit_control' => true])->assertRedirect();
        $this->assertTrue(AccountingSetting::requiresOpenDepositControl());
        $this->assertSame(21, AccountingSetting::startDay());

        $cashier = User::factory()->create();
        $cashier->assignRole('cashier');
        $this->actingAs($cashier)->post('/settings/accounting', ['period_start_day' => 21, 'require_open_deposit_control' => false])->assertForbidden();
        $this->assertTrue(AccountingSetting::requiresOpenDepositControl());
    }
}
