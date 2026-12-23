<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StorePaymentRequest;
use App\Http\Resources\PaymentResource;
use App\Models\Order;
use App\Models\Payment;
use App\Services\PaymentService;
use App\Services\PosCheckoutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PaymentController extends Controller
{
    public function __construct(private PaymentService $paymentService) {}

    public function store(StorePaymentRequest $request, PosCheckoutService $checkout): JsonResponse
    {
        $data = $request->validated();
        $order = Order::findOrFail($data['order_id']);

        $payment = $checkout->collectPayment($order, $data, $data['client_id'] ?? null);

        return response()->json(new PaymentResource($payment), $payment->wasRecentlyCreated ? 201 : 200);
    }

    public function orderPayments(int $orderId): JsonResponse
    {
        $payments = Payment::where('order_id', $orderId)
            ->orderByDesc('created_at')
            ->get();

        return response()->json(PaymentResource::collection($payments));
    }

    public function correctTender(Request $request, Order $order, Payment $payment): JsonResponse
    {
        abort_unless($request->user()?->hasRole('admin'), 403);
        abort_unless((int) $payment->order_id === (int) $order->id, 404);

        $data = $request->validate([
            'payment_tender_id' => ['required', 'integer', Rule::exists('payment_tenders', 'id')->where('is_active', true)],
            'expected_payment_tender_id' => ['present', 'nullable', 'integer'],
        ]);

        $corrected = $this->paymentService->correctTender(
            $order,
            $payment,
            (int) $data['payment_tender_id'],
            $data['expected_payment_tender_id'] === null ? null : (int) $data['expected_payment_tender_id'],
        );

        return response()->json([
            'id' => $corrected->id,
            'payment_tender_id' => $corrected->payment_tender_id,
            'tender' => $corrected->method,
        ]);
    }

    public function refund(Payment $payment): JsonResponse
    {
        $this->authorize('update', $payment);

        $refundData = request()->validate([
            'amount' => 'required|numeric|min:0.01',
            'reason' => 'nullable|string',
        ]);

        $refund = $this->paymentService->refundPayment($payment, $refundData);

        return response()->json($refund, 201);
    }
}
