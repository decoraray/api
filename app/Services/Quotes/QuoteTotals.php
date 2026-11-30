<?php

namespace App\Services\Quotes;

use App\Models\Quote;

class QuoteTotals
{
    /**
     * @return array{lines:int,shipping:int,discount:int,payable:int,deposit:int,paid:int,remaining:int}
     */
    public static function for(Quote $quote): array
    {
        $lines = 0;
        foreach ($quote->lines as $line) {
            $lines += (int) $line->quantity * (int) $line->unit_price;
        }

        $paid = 0;
        $payable = null;
        if ($quote->order_id) {
            // The order governs the balance: its lines may have been edited since the quote.
            $order = \App\Models\Order::whereKey($quote->order_id)->first(['id', 'total', 'discount_amount']);
            $payable = $order?->payableTotal();
            $paid = (int) \App\Models\Payment::where('order_id', $quote->order_id)
                ->where('status', 'paid')
                ->sum('amount');
        }

        return self::compute(
            $lines,
            $quote->shipping_mode,
            (int) $quote->shipping_amount,
            (int) $quote->discount,
            (int) $quote->deposit_percent,
            $paid,
            $payable
        );
    }

    /** `$orderPayable` replaces what is owed once there is an order; the deposit stays as quoted. */
    public static function compute(int $lines, string $shippingMode, int $shippingAmount, int $discount, int $depositPercent, int $paid = 0, ?int $orderPayable = null): array
    {
        $shipping = $shippingMode === 'on_delivery' ? 0 : $shippingAmount;
        $payable = $lines + $shipping - $discount;
        $deposit = (int) (round($payable * $depositPercent / 100 / 1000) * 1000);
        $payable = $orderPayable ?? $payable;

        return [
            'lines' => $lines,
            'shipping' => $shipping,
            'discount' => $discount,
            'payable' => $payable,
            'deposit' => $deposit,
            'paid' => $paid,
            'remaining' => $payable - $paid,
        ];
    }
}
