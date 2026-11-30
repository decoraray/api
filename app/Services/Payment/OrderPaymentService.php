<?php

namespace App\Services\Payment;

use App\Enums\PaymentMethods;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Quote;
use App\Models\User;
use App\Services\Leads\LeadService;
use App\Services\Quotes\QuoteService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Money staff received on an existing order. The one place that holds the overpayment rule, whether the payment is
 * recorded from the order or from its quote.
 */
class OrderPaymentService
{
    public function __construct(private PaymentReceiptRules $receipts)
    {
    }

    public function record(Order $order, int $amount, string $method, string $paidAt, ?string $reference, ?User $staff, array $receiptIds = []): Payment
    {
        $methodEnum = PaymentMethods::fromName($method);
        $this->receipts->assertAllowed($methodEnum, $receiptIds);

        [$payment, $quote] = DB::transaction(function () use ($order, $amount, $methodEnum, $paidAt, $reference, $staff, $receiptIds) {
            // Order before quote, the same order an edit of the lines takes them in.
            $order = Order::whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            if ($order->isClosed()) {
                throw ValidationException::withMessages(['order' => ['سفارش لغو یا مرجوع شده است و پرداخت جدید ثبت نمی‌شود.']]);
            }
            if ($amount > $order->payableTotal() - $order->paidAmount()) {
                throw ValidationException::withMessages(['amount' => ['مبلغ پرداخت بیشتر از مانده سفارش است.']]);
            }

            $payment = new Payment([
                'uuid' => (string) Str::uuid(),
                'user_phone' => $order->phone,
                'amount' => $amount,
                'status' => Payment::STATUS_PAID,
                'method' => $methodEnum->value,
                'gateway' => null,
                'ref_id' => $reference,
                'user_id' => $order->user_id,
                'order_id' => $order->id,
            ]);
            $payment->created_at = $payment->updated_at = Carbon::parse($paidAt);
            $payment->save();
            $this->receipts->attach($payment, $receiptIds, $staff);

            $quote = Quote::where('order_id', $order->id)->lockForUpdate()->first();
            if ($quote) {
                app(QuoteService::class)->syncPaymentStatus($quote);
            }

            return [$payment, $quote];
        });

        if ($quote?->lead_id) {
            app(LeadService::class)->quotePaid($quote, $payment, false, $staff);
        }

        return $payment;
    }
}
