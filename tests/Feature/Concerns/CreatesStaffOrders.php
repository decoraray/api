<?php

namespace Tests\Feature\Concerns;

use App\Models\Order;
use App\Models\Shipping;
use App\Models\User;
use App\Models\Variation;
use App\Services\Auth\AuthService;

/** Staff orders made through the API, and the request that edits their lines. */
trait CreatesStaffOrders
{
    private ?Variation $variation = null;

    private ?Shipping $shipping = null;

    protected function authFor(string $role): array
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return ['Authorization' => 'Bearer ' . AuthService::createToken($user)];
    }

    protected function variation(): Variation
    {
        return $this->variation ??= Variation::factory()->create(['price' => 1000000]);
    }

    /** A confirmed staff order: 2 × 1,000,000 and 100,000 shipping unless overridden. */
    protected function staffOrder(array $over = []): Order
    {
        $this->shipping ??= Shipping::factory()->create(['default_price' => 100000, 'additional_percent' => 0]);

        $response = $this->postJson('/api/v1/admin/orders', array_merge([
            'phone' => '09120000000',
            'customer_name' => 'علی رضایی',
            'lines' => [['variation_id' => $this->variation()->id, 'quantity' => 2]],
            'address' => 'تهران، خیابان آزادی',
            'shipping_id' => $this->shipping->id,
            'shipping_price' => 100000,
            'payment_method' => 'CARD',
        ], $over), $this->authFor('Sales'))->assertStatus(201);

        return Order::where('uuid', $response->json('data.uuid'))->firstOrFail();
    }

    /** The order's lines as the edit form sends them back. */
    protected function currentLines(Order $order): array
    {
        return $order->items()->orderBy('id')->get()->map(fn ($i) => [
            'id' => $i->id,
            'variation_id' => $i->variation_id,
            'title' => $i->title,
            'quantity' => $i->quantity,
            'unit_price' => (int) $i->price,
            'description' => $i->description,
            'dimensions' => $i->dimensions,
            'color' => $i->color,
            'color_id' => $i->color_id,
            'design_id' => $i->design_id,
        ])->all();
    }

    protected function putLines(Order $order, array $lines, array $over = [], string $role = 'Sales')
    {
        return $this->putJson("/api/v1/admin/orders/{$order->uuid}/lines", $over + [
            'lines' => $lines,
            'shipping_price' => 100000,
            'discount_amount' => 0,
        ], $this->authFor($role));
    }
}
