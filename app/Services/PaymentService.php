<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\AuditLog;
use App\Models\FinancialTransaction;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentTender;
use App\Models\Refund;
use Illuminate\Support\Facades\DB;

class PaymentService
{
    public function processPayment(Order $order, array $paymentData): Payment
    {
        return DB::transaction(function () use ($order, $paymentData) {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            abort_if($order->status === OrderStatus::CANCELLED->value || in_array($order->payment_status, ['voided', 'refunded'], true), 409, 'This order cannot accept payments.');

            $collected = Payment::where('order_id', $order->id)
                ->where('status', PaymentStatus::COMPLETED->value);
            $paid = (int) round((float) $collected->sum('amount') * 100);
            $total = (int) round((float) $order->total_amount * 100);
            $amount = (int) round((float) $paymentData['amount'] * 100);
            // Mobile checkout can settle a fully discounted order once at zero.
            $zeroSettlement = $total === 0 && $amount === 0 && ! $collected->exists();
            $remaining = max(0, $total - $paid);

            abort_if($order->payment_status === 'paid' || ($remaining === 0 && ! $zeroSettlement), 409, 'This order is already paid.');
            abort_if($amount > $remaining, 409, 'Payment exceeds the remaining balance. Refresh the order before collecting.');
            abort_if($amount <= 0 && ! $zeroSettlement, 422, 'Payment must be greater than zero.');

            $tender = PaymentTender::findOrFail($paymentData['payment_tender_id']);

            $payment = Payment::create([
                'order_id' => $order->id,
                'user_id' => auth()->id(),
                'amount' => $amount / 100,
                'method' => $tender->name,
                'payment_tender_id' => $tender->id,
                'status' => PaymentStatus::COMPLETED->value,
                'reference' => $paymentData['reference'] ?? null,
                'notes' => $paymentData['notes'] ?? null,
            ]);

            FinancialTransaction::create([
                'type' => 'payment',
                'amount' => $payment->amount,
                'description' => "Payment for Order #{$order->id} via {$tender->name}",
                'order_id' => $order->id,
                'payment_id' => $payment->id,
                'payment_tender_id' => $tender->id,
                'user_id' => auth()->id(),
                'transacted_at' => now(),
            ]);

            if ($paid + $amount >= $total) {
                $order->update(['payment_status' => 'paid']);
            }

            return $payment;
        });
    }

    /**
     * Correct classification, never collect again. The payment and its original
     * ledger credit must remain tied to the same tender and amount.
     */
    public function correctTender(Order $order, Payment $payment, int $tenderId, ?int $expectedTenderId): Payment
    {
        return DB::transaction(function () use ($order, $payment, $tenderId, $expectedTenderId) {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            $payment = $order->payments()->lockForUpdate()->findOrFail($payment->id);

            abort_if($order->status === OrderStatus::CANCELLED->value || in_array($order->payment_status, ['voided', 'refunded'], true), 422, 'This order cannot be corrected.');
            abort_if($payment->status !== PaymentStatus::COMPLETED->value || $payment->refunds()->exists(), 422, 'Only completed, unrefunded payments can be corrected.');

            $tender = PaymentTender::query()->lockForUpdate()->findOrFail($tenderId);
            abort_unless($tender->is_active, 422, 'Choose an active payment tender.');
            $currentId = $payment->payment_tender_id === null ? null : (int) $payment->payment_tender_id;
            $entries = $payment->financialTransactions()->where('type', 'payment')->lockForUpdate()->get();
            $entry = $entries->first();
            abort_unless(
                $entries->count() === 1
                    && (int) $entry->order_id === (int) $order->id
                    && (int) round((float) $entry->amount * 100) === (int) round((float) $payment->amount * 100)
                    && ($entry->payment_tender_id === null ? null : (int) $entry->payment_tender_id) === $currentId,
                422,
                'The payment and ledger do not match. Review the ledger before correcting this tender.',
            );

            if ($currentId === $tenderId) {
                return $payment;
            }
            abort_unless($currentId === $expectedTenderId, 409, 'Payment tender changed. Refresh the order and try again.');

            $old = ['payment_tender_id' => $currentId, 'method' => $payment->method, 'ledger_id' => $entry->id, 'ledger_description' => $entry->description];
            $payment->update(['payment_tender_id' => $tender->id, 'method' => $tender->name]);
            $entry->update([
                'payment_tender_id' => $tender->id,
                'description' => "Payment for Order #{$order->id} via {$tender->name}",
            ]);

            // Audit is part of the transaction: a correction cannot silently
            // overwrite its previous classification without a trace.
            AuditLog::create([
                'user_id' => auth()->id(),
                'action' => 'correct_payment_tender',
                'model_type' => Payment::class,
                'model_id' => $payment->id,
                'old_values' => $old,
                'new_values' => ['payment_tender_id' => $tender->id, 'method' => $tender->name, 'ledger_id' => $entry->id, 'ledger_description' => $entry->description],
                'description' => "Payment tender correction for Order #{$order->id}",
            ]);

            return $payment;
        });
    }

    public function refundPayment(Payment $payment, array $refundData): Refund
    {
        return DB::transaction(function () use ($payment, $refundData) {
            Order::query()->lockForUpdate()->findOrFail($payment->order_id);
            $payment = Payment::query()->lockForUpdate()->findOrFail($payment->id);
            $refund = Refund::create([
                'payment_id' => $payment->id,
                'user_id' => auth()->id(),
                'amount' => $refundData['amount'],
                'status' => PaymentStatus::COMPLETED->value,
                'reason' => $refundData['reason'] ?? null,
            ]);
            $payment->update(['status' => PaymentStatus::REFUNDED->value]);
            $payment->order->update(['payment_status' => 'refunded']);

            // Reverse the money in the ledger: a negative payment in the same tender, so
            // revenue, running balances and deposit snapshots all drop by the refund.
            FinancialTransaction::create([
                'type' => 'payment',
                'amount' => -abs((float) $refundData['amount']),
                'description' => "Refund for Order #{$payment->order_id}"
                    .(! empty($refundData['reason']) ? ": {$refundData['reason']}" : ''),
                'order_id' => $payment->order_id,
                'payment_id' => $payment->id,
                'payment_tender_id' => $payment->payment_tender_id,
                'user_id' => auth()->id(),
                'transacted_at' => now(),
            ]);

            return $refund;
        });
    }
}
