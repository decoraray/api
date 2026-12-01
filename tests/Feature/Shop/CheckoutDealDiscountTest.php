<?php

namespace Tests\Feature\Shop;

use App\Models\Address;
use App\Models\Deal;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Shipping;
use App\Models\User;
use App\Models\Variation;
use App\Services\Auth\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** A product in a deal is sold at the sale price: the deal must come off once, not twice. */
class CheckoutDealDiscountTest extends TestCase
{
    use RefreshDatabase;

    /** A signed-in customer with `$quantity` of a 100,000 variation whose product is 10% off, in the cart. */
    private function cartWithDeal(int $quantity = 1): array
    {
        Shipping::factory()->create(['id' => 1]);
        Http::fake(['*/v3/pay' => Http::response(['paymentCode' => 'abc123'], 200)]);

        $user = User::factory()->create(['phone' => '09120000000']);
        $address = Address::factory()->create(['user_id' => $user->id]);
        $variation = Variation::factory()->create(['price' => 100000]);
        $deal = Deal::create(['slug' => 'ten-off', 'description' => '۱۰٪', 'active' => 1, 'discount' => 10]);
        $variation->product->forceFill(['deal_id' => $deal->id])->save();

        $headers = ['Authorization' => 'Bearer ' . AuthService::createToken($user)];
        for ($i = 0; $i < $quantity; $i++) {
            $this->postJson('/api/v1/add', ['variation' => $variation->id], $headers)->assertStatus(200);
        }

        return [$headers, $address];
    }

    private function checkout(array $headers, Address $address, string $method): Order
    {
        $this->postJson('/api/v1/checkout', [
            'address_id' => $address->uuid, 'payment_method' => $method, 'gateway' => 'payping',
        ], $headers)->assertStatus(201);

        return Order::sole();
    }

    /** What the customer owes: the sale price of the goods plus the shipping the order charged. */
    private function owed(Order $order): int
    {
        $goods = (int) $order->items->sum(fn ($item) => $item->price * $item->quantity);
        $shipping = (int) $order->total - $goods;

        return $goods + $shipping;
    }

    public function test_the_cart_prices_a_deal_product_at_the_sale_price()
    {
        [$headers] = $this->cartWithDeal(2);

        // Cart spec: total at sale prices; the discount is what was saved against the old prices.
        $this->getJson('/api/v1/cart', $headers)->assertOk()
            ->assertJsonPath('total', 180000)
            ->assertJsonPath('discount_amount', 20000);
    }

    public function test_an_online_payment_takes_the_deal_off_once()
    {
        [$headers, $address] = $this->cartWithDeal(2);

        $order = $this->checkout($headers, $address, 'online');

        $this->assertSame(180000, (int) $order->items->sum(fn ($item) => $item->price * $item->quantity), 'items are saved at the sale price');
        $this->assertSame($this->owed($order), (int) Payment::sole()->amount);
    }

    public function test_a_partial_payment_is_60_percent_of_what_is_owed()
    {
        [$headers, $address] = $this->cartWithDeal();

        $order = $this->checkout($headers, $address, 'partial');

        $this->assertSame((int) round($this->owed($order) * 0.6), (int) Payment::sole()->amount);
    }

    public function test_a_cash_order_owes_the_sale_price_plus_shipping()
    {
        [$headers, $address] = $this->cartWithDeal();

        $order = $this->checkout($headers, $address, 'cash');

        $this->assertSame($this->owed($order), $order->payableTotal());
    }
}
