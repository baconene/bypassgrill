<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Category;
use App\Models\FinancialTransaction;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentTender;
use App\Models\Product;
use App\Models\User;
use App\Services\DepositSnapshot;
use App\Services\OrderService;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OrderPaymentTenderCorrectionTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('admin', 'web'));
        $this->actingAs($admin);
        $cash = PaymentTender::create(['name' => 'Cash', 'is_active' => true]);
        $gcash = PaymentTender::create(['name' => 'GCash', 'is_active' => true]);
        $category = Category::create(['name' => 'Platters', 'slug' => 'platters']);
        $product = Product::create(['name' => 'Platter', 'category_id' => $category->id, 'price' => 1945, 'is_active' => true]);
        $order = app(OrderService::class)->createOrder([
            'order_type' => 'takeout',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ]);
        $payment = app(PaymentService::class)->processPayment($order, ['amount' => 1000, 'payment_tender_id' => $cash->id, 'reference' => 'original']);
        $second = app(PaymentService::class)->processPayment($order, ['amount' => 945, 'payment_tender_id' => $cash->id]);

        return [$order->fresh(), $payment, $second, $cash, $gcash];
    }

    private function path(Order $order, Payment $payment): string
    {
        return "/api/v1/orders/{$order->id}/payments/{$payment->id}/tender";
    }

    public function test_corrects_only_the_selected_payment_and_its_ledger_entry_without_inflating_balance(): void
    {
        [$order, $payment, $second, $cash, $gcash] = $this->fixture();
        $entry = $payment->financialTransactions()->sole();
        $items = $order->items()->get()->toArray();
        $orderState = $order->getAttributes();
        $snapshot = app(DepositSnapshot::class)->capture(now());
        $payload = ['payment_tender_id' => $gcash->id, 'expected_payment_tender_id' => $cash->id];

        $this->withoutVite()->get("/orders/{$order->id}")->assertOk()->assertInertia(fn ($page) => $page
            ->component('OrderDetail')->where('canCorrectTender', true)->where('order.payments.0.payment_tender_id', $cash->id));
        $this->patchJson($this->path($order, $payment), $payload)->assertOk()->assertJsonPath('tender', 'GCash');
        $this->patchJson($this->path($order, $payment), $payload)->assertOk();

        $this->assertEquals(1000, $payment->fresh()->amount);
        $this->assertSame('original', $payment->fresh()->reference);
        $this->assertSame('GCash', $payment->fresh()->method);
        $this->assertEquals($gcash->id, $payment->fresh()->payment_tender_id);
        $this->assertEquals($gcash->id, $entry->fresh()->payment_tender_id);
        $this->assertEquals($entry->transacted_at, $entry->fresh()->transacted_at);
        $this->assertEquals($cash->id, $second->fresh()->payment_tender_id);
        $this->assertEquals($cash->id, $second->financialTransactions()->sole()->payment_tender_id);
        $this->assertSame($items, $order->items()->get()->toArray());
        $this->assertSame($orderState, $order->fresh()->getAttributes());
        $this->assertDatabaseCount('payments', 2);
        $this->assertDatabaseCount('financial_transactions', 3);
        $after = app(DepositSnapshot::class)->capture(now());
        $this->assertEquals($snapshot['running_balance'], $after['running_balance']);
        $this->assertEquals(1945, $after['running_balance']);
        $this->assertEquals(1000, array_column($after['balance_by_tender'], 'balance', 'id')[$gcash->id]);
        $this->assertEquals(945, array_column($after['balance_by_tender'], 'balance', 'id')[$cash->id]);
        $audit = AuditLog::where('action', 'correct_payment_tender')->sole();
        $this->assertEquals($cash->id, $audit->old_values['payment_tender_id']);
        $this->assertEquals($gcash->id, $audit->new_values['payment_tender_id']);
    }

    public function test_rejects_stale_inactive_inconsistent_and_unauthorized_corrections(): void
    {
        [$order, $payment, $second, $cash, $gcash] = $this->fixture();
        $url = $this->path($order, $payment);
        $payload = ['payment_tender_id' => $gcash->id, 'expected_payment_tender_id' => $cash->id];
        $this->patchJson($url, ['payment_tender_id' => $gcash->id, 'expected_payment_tender_id' => null])->assertConflict();
        $otherOrder = Order::create(['user_id' => auth()->id(), 'order_type' => 'takeout', 'status' => 'pending', 'payment_status' => 'pending']);
        $this->patchJson($this->path($otherOrder, $payment), $payload)->assertNotFound();
        $gcash->update(['is_active' => false]);
        $this->patchJson($url, $payload)->assertUnprocessable();
        $gcash->update(['is_active' => true]);
        $entry = $payment->financialTransactions()->sole();
        $entry->update(['amount' => 999]);
        $this->patchJson($url, $payload)->assertUnprocessable();
        $entry->update(['amount' => 1000]);
        $cashier = User::factory()->create();
        $cashier->assignRole(Role::findOrCreate('cashier', 'web'));
        $this->actingAs($cashier)->patchJson($url, $payload)->assertForbidden();
        $this->assertEquals($cash->id, $payment->fresh()->payment_tender_id);
        $this->assertEquals($cash->id, $entry->fresh()->payment_tender_id);
        $this->assertSame(0, AuditLog::where('action', 'correct_payment_tender')->count());
    }

    public function test_refund_after_correction_uses_the_corrected_tender_and_cannot_be_recategorized(): void
    {
        [$order, $payment, , $cash, $gcash] = $this->fixture();
        $this->patchJson($this->path($order, $payment), ['payment_tender_id' => $gcash->id, 'expected_payment_tender_id' => $cash->id])->assertOk();
        // Pass the stale instance intentionally: the refund must load the current tender.
        app(PaymentService::class)->refundPayment($payment, ['amount' => 1000]);
        $this->assertEquals($gcash->id, FinancialTransaction::where('payment_id', $payment->id)->where('amount', '<', 0)->sole()->payment_tender_id);
        $this->patchJson($this->path($order, $payment), ['payment_tender_id' => $cash->id, 'expected_payment_tender_id' => $gcash->id])->assertUnprocessable();
    }
}
