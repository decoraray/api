<?php

namespace Tests\Feature\Admin;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Quote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CreatesStaffOrders;
use Tests\Feature\Concerns\UploadsReceipts;
use Tests\TestCase;

class OrderPaymentTest extends TestCase
{
    use CreatesStaffOrders;
    use RefreshDatabase;
    use UploadsReceipts;

    private function order10m(): Order
    {
        return $this->staffOrder([
            'lines' => [['title' => 'کتابخانه', 'quantity' => 1, 'unit_price' => 9900000]],
            'payment' => ['amount' => 3000000, 'method' => 'CASH_RECEIVED'],
        ]);
    }

    private function pay(Order $order, int $amount, array $over = [], ?array $headers = null)
    {
        return $this->postJson("/api/v1/admin/orders/{$order->uuid}/payments", $over + [
            'amount' => $amount,
            'method' => 'CASH_RECEIVED',
            'paid_at' => '2026-11-20',
        ], $headers ?? $this->authFor('Sales'));
    }

    public function test_the_balance_is_collected_on_delivery()
    {
        $order = $this->order10m();

        $this->pay($order, 7000000, ['reference' => 'R-1'])->assertStatus(201)
            ->assertJsonPath('data.paid', 10000000)
            ->assertJsonPath('data.remaining', 0)
            ->assertJsonPath('data.can_record_payment', false);

        $payment = Payment::where('order_id', $order->id)->latest('id')->first();
        $this->assertSame([null, 'R-1', '2026-11-20'], [$payment->gateway, $payment->ref_id, $payment->created_at->toDateString()]);
        $this->assertSame($order->user_id, $payment->user_id);
    }

    public function test_an_overpayment_is_refused()
    {
        $order = $this->order10m();

        $this->pay($order, 7000001)->assertStatus(422)->assertJsonValidationErrors('amount');

        $this->assertSame(1, Payment::count());
    }

    public function test_a_closed_order_takes_no_payment()
    {
        $order = $this->order10m();
        foreach ([OrderStatus::CANCELED, OrderStatus::RETURNED] as $status) {
            $order->update(['status' => $status->value]);

            $this->pay($order, 1000)->assertStatus(422)->assertJsonValidationErrors('order');
        }
    }

    public function test_a_card_payment_needs_its_receipt()
    {
        $order = $this->order10m();
        $headers = $this->authFor('Sales');

        $this->pay($order, 1000, ['method' => 'CARD'], $headers)->assertStatus(422)->assertJsonValidationErrors('receipt_ids');

        $receipt = $this->uploadReceipt($headers);
        $this->pay($order, 1000, ['method' => 'CARD', 'receipt_ids' => [$receipt]], $headers)->assertStatus(201);
        $this->assertSame(1, Payment::latest('id')->first()->attachments()->count());
    }

    public function test_technic_may_not_record_payments()
    {
        $this->pay($this->order10m(), 1000, [], $this->authFor('Technic'))->assertStatus(403);
    }

    public function test_paying_the_rest_on_the_order_marks_its_quote_paid()
    {
        $headers = $this->authFor('Sales');
        $id = $this->postJson('/api/v1/admin/quotes', [
            'customer_name' => 'علی', 'phone' => '09123456789', 'address' => 'تهران', 'shipping_mode' => 'on_delivery',
            'lines' => [['description' => 'جلومبلی', 'quantity' => 1, 'unit_price' => 10000000]],
        ], $headers)->assertStatus(201)->json('data.id');
        $this->postJson("/api/v1/admin/quotes/{$id}/payments", ['amount' => 6000000, 'method' => 'CASH_RECEIVED', 'paid_at' => '2026-11-15'], $headers)->assertStatus(201);
        $quote = Quote::findOrFail($id);
        $this->assertSame('deposit_paid', $quote->status);

        $this->pay(Order::findOrFail($quote->order_id), 4000000)->assertStatus(201);

        $this->assertSame('paid', $quote->fresh()->status);
    }
}
