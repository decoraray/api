<?php

namespace Tests\Feature\Admin;

use App\Models\Order;
use App\Models\Product;
use App\Models\Quote;
use App\Models\User;
use App\Models\Variation;
use App\Services\Auth\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The finer permissions: each one is checked where the spec says, and nothing else is affected. */
class GranularPermissionsTest extends TestCase
{
    use RefreshDatabase;

    private function with(string ...$permissions): array
    {
        $user = User::factory()->create();
        $user->givePermissionTo($permissions);

        return ['Authorization' => 'Bearer ' . AuthService::createToken($user)];
    }

    private function owner(): array
    {
        $user = User::factory()->create();
        $user->assignRole('SuperAdmin');

        return ['Authorization' => 'Bearer ' . AuthService::createToken($user)];
    }

    // --- products and prices -----------------------------------------------------

    public function test_product_edit_does_not_include_delete_categories_or_discounts()
    {
        $h = $this->with('catalog.view', 'products.edit');
        $product = Product::factory()->create(['title' => 'قدیمی']);
        $variation = Variation::factory()->create();

        $this->putJson("/api/v1/admin/products/{$product->id}", ['title' => 'جدید'], $h)->assertOk();
        $this->putJson("/api/v1/admin/variations/{$variation->id}", ['stock' => 20], $h)->assertOk();

        $this->deleteJson("/api/v1/admin/products/{$product->id}", [], $h)->assertForbidden();
        $this->deleteJson("/api/v1/admin/variations/{$variation->id}", [], $h)->assertForbidden();
        $this->postJson('/api/v1/admin/categories', ['name' => 'x'], $h)->assertForbidden();
        $this->postJson('/api/v1/admin/colors', ['name' => 'x'], $h)->assertForbidden();
        $this->postJson('/api/v1/admin/materials', ['name' => 'x'], $h)->assertForbidden();
        $this->postJson('/api/v1/admin/deals', [], $h)->assertForbidden();
        $this->postJson('/api/v1/admin/discount', [], $h)->assertForbidden();

        $this->assertDatabaseHas('products', ['id' => $product->id]);
        $this->assertDatabaseHas('variations', ['id' => $variation->id]);
    }

    public function test_each_catalogue_permission_opens_only_its_own_writes()
    {
        $product = Product::factory()->create();
        $variation = Variation::factory()->create();

        $this->deleteJson("/api/v1/admin/variations/{$variation->id}", [], $this->with('products.delete'))->assertStatus(204);
        $this->postJson('/api/v1/admin/categories', [], $this->with('categories.manage'))->assertStatus(422);
        $this->postJson('/api/v1/admin/deals', [], $this->with('discounts.manage'))->assertStatus(422);
        $this->putJson("/api/v1/admin/products/{$product->id}", ['title' => 'x'], $this->with('categories.manage', 'discounts.manage', 'products.delete'))->assertForbidden();
    }

    public function test_a_price_cannot_change_without_prices_edit()
    {
        $h = $this->with('catalog.view', 'products.edit');
        $variation = Variation::factory()->create(['price' => 7_000_000, 'stock' => 5]);

        $this->putJson("/api/v1/admin/variations/{$variation->id}", ['price' => 6_500_000], $h)->assertForbidden();
        $this->assertEquals(7_000_000, $variation->fresh()->price);

        // Leaving the price as it was is not a change, and neither is another field.
        $this->putJson("/api/v1/admin/variations/{$variation->id}", ['price' => 7_000_000, 'stock' => 9], $h)->assertOk();
        $this->assertSame(9, (int) $variation->fresh()->stock);

        $this->putJson("/api/v1/admin/variations/{$variation->id}", ['price' => 6_500_000], $this->with('products.edit', 'prices.edit'))->assertOk();
        $this->assertEquals(6_500_000, $variation->fresh()->price);
    }

    public function test_a_new_variation_needs_prices_edit()
    {
        $product = Product::factory()->create();
        $body = ['product_id' => $product->id, 'price' => 1_000_000, 'stock' => 1, 'active' => true, 'colors' => ['قرمز']];

        $this->postJson('/api/v1/admin/variations', $body, $this->with('products.edit'))->assertForbidden();
        $this->assertDatabaseCount('variations', 0);

        $this->postJson('/api/v1/admin/variations', $body, $this->with('products.edit', 'prices.edit'))->assertSuccessful();
    }

    public function test_saving_a_product_form_refuses_a_changed_price_before_deleting_anything()
    {
        $product = Product::factory()->create();
        $variation = Variation::factory()->create(['product_id' => $product->id, 'price' => 2_000_000, 'size' => '120']);
        $h = $this->with('catalog.view', 'products.edit');
        $row = fn (int $price) => [['id' => $variation->id, 'colors' => ['قرمز'], 'size' => '120', 'price' => $price]];

        $this->postJson("/api/v1/admin/products/{$product->id}/variations", $row(1_500_000), $h)->assertForbidden();
        $this->assertEquals(2_000_000, $variation->fresh()->price);

        // A form that only touches other fields keeps its prices and goes through.
        $this->postJson("/api/v1/admin/products/{$product->id}/variations", $row(2_000_000), $h)->assertSuccessful();

        // A row that is new counts as a price change.
        $more = array_merge($row(2_000_000), [['colors' => ['آبی'], 'size' => '90', 'price' => 900_000]]);
        $this->postJson("/api/v1/admin/products/{$product->id}/variations", $more, $h)->assertForbidden();
        $this->assertSame(1, Variation::where('product_id', $product->id)->count());

        $this->postJson("/api/v1/admin/products/{$product->id}/variations", $more, $this->with('products.edit', 'prices.edit'))->assertSuccessful();
        $this->assertSame(2, Variation::where('product_id', $product->id)->count());
    }

    public function test_the_product_form_cannot_drop_a_variation_without_products_delete()
    {
        $product = Product::factory()->create();
        $keep = Variation::factory()->create(['product_id' => $product->id, 'price' => 2_000_000, 'size' => '120']);
        $drop = Variation::factory()->create(['product_id' => $product->id, 'price' => 3_000_000, 'size' => '90']);
        $both = [
            ['id' => $keep->id, 'colors' => ['قرمز'], 'size' => '120', 'price' => 2_000_000],
            ['id' => $drop->id, 'colors' => ['قرمز'], 'size' => '90', 'price' => 3_000_000],
        ];
        $url = "/api/v1/admin/products/{$product->id}/variations";
        $editor = $this->with('catalog.view', 'products.edit', 'prices.edit');

        $this->postJson($url, [$both[0]], $editor)->assertForbidden();
        $this->assertSame(2, Variation::where('product_id', $product->id)->count());

        // Saving all of them again is fine, and so is dropping one with products.delete.
        $this->postJson($url, $both, $editor)->assertSuccessful();
        $this->postJson($url, [$both[0]], $this->with('products.edit', 'prices.edit', 'products.delete'))->assertSuccessful();
        $this->assertSame(1, Variation::where('product_id', $product->id)->count());
    }

    // --- orders ------------------------------------------------------------------

    public function test_creating_an_order_does_not_include_editing_one()
    {
        $order = Order::factory()->create(['source' => 'staff', 'status' => 'تایید شده']);
        $body = ['address' => 'کرج', 'city' => 'کرج', 'county' => null, 'postal_code' => '3111111111', 'phone' => $order->phone, 'description' => 'x'];

        $this->putJson("/api/v1/admin/orders/{$order->uuid}/details", $body, $this->with('orders.view', 'orders.create'))->assertForbidden();
        $this->putJson("/api/v1/admin/orders/{$order->uuid}/lines", [], $this->with('orders.view', 'orders.create'))->assertForbidden();
        $this->putJson("/api/v1/admin/orders/{$order->uuid}/details", $body, $this->with('orders.view', 'orders.edit'))->assertOk();
    }

    public function test_cancelling_needs_orders_cancel_but_other_statuses_do_not()
    {
        $h = $this->with('orders.view', 'orders.update-status');
        $order = Order::factory()->create(['status' => 'تایید شده']);

        $this->patchJson("/api/v1/admin/orders/{$order->uuid}", ['status' => 'CNC'], $h)->assertOk();
        $this->assertSame('سی ان سی', $order->fresh()->status);

        foreach (['CANCELED', 'RETURNED'] as $status) {
            $this->patchJson("/api/v1/admin/orders/{$order->uuid}", ['status' => $status], $h)->assertForbidden();
        }
        $this->assertSame('سی ان سی', $order->fresh()->status);

        $this->patchJson("/api/v1/admin/orders/{$order->uuid}", ['status' => 'CANCELED'], $this->with('orders.update-status', 'orders.cancel'))->assertOk();
        $this->assertSame('لغو شده', $order->fresh()->status);
    }

    public function test_an_unchanged_cancelled_status_is_not_a_cancellation()
    {
        $order = Order::factory()->create(['status' => 'لغو شده']);

        $this->patchJson("/api/v1/admin/orders/{$order->uuid}", ['status' => 'CANCELED'], $this->with('orders.update-status'))->assertOk();
    }

    public function test_contact_details_are_absent_without_orders_contact()
    {
        $order = Order::factory()->create(['phone' => '9121112233', 'address' => 'تهران، خیابان آزادی', 'city' => 'تهران']);
        $plain = $this->with('orders.view');
        $full = $this->with('orders.view', 'orders.contact');

        $list = $this->getJson('/api/v1/admin/orders', $plain)->assertOk()->json('data.0');
        $this->assertArrayNotHasKey('phone', $list);
        $this->assertSame('تهران', $list['city']);

        $show = $this->getJson("/api/v1/admin/orders/{$order->id}", $plain)->assertOk()->json('data');
        foreach (['phone', 'address', 'county', 'postal_code'] as $key) {
            $this->assertArrayNotHasKey($key, $show);
        }
        $this->assertSame($order->uuid, $show['uuid']);
        $this->assertStringNotContainsString('9121112233', json_encode($show));

        $this->assertSame('9121112233', $this->getJson('/api/v1/admin/orders', $full)->json('data.0.phone'));
        $this->assertSame('تهران، خیابان آزادی', $this->getJson("/api/v1/admin/orders/{$order->id}", $full)->json('data.address'));
    }

    // --- quotes ------------------------------------------------------------------

    private function payload(array $over = []): array
    {
        return array_merge([
            'customer_name' => 'علی رضایی',
            'phone' => '09123456789',
            'address' => 'تهران',
            'shipping_mode' => 'on_delivery',
            'lines' => [['description' => 'جلومبلی', 'dimensions' => '150×90×35', 'color' => 'گردو', 'quantity' => 2, 'unit_price' => 10_000_000]],
        ], $over);
    }

    private function quote(array $over = []): Quote
    {
        $id = $this->postJson('/api/v1/admin/quotes', $this->payload($over), $this->owner())->assertCreated()->json('data.id');

        return Quote::findOrFail($id);
    }

    public function test_quote_view_lists_but_cannot_change_anything()
    {
        $quote = $this->quote();
        $view = $this->with('quotes.view');

        $this->getJson('/api/v1/admin/quotes', $view)->assertOk();
        $this->getJson("/api/v1/admin/quotes/{$quote->id}", $view)->assertOk();
        $this->postJson('/api/v1/admin/quotes', $this->payload(), $view)->assertForbidden();
        $this->putJson("/api/v1/admin/quotes/{$quote->id}", $this->payload(), $view)->assertForbidden();
        $this->postJson("/api/v1/admin/quotes/{$quote->id}/cancel", [], $view)->assertForbidden();
        $this->assertNotSame('cancelled', $quote->fresh()->status);

        $this->getJson('/api/v1/admin/quotes', $this->with('quotes.edit'))->assertForbidden();
    }

    public function test_a_discount_needs_quotes_discount()
    {
        $edit = $this->with('quotes.edit');

        $this->postJson('/api/v1/admin/quotes', $this->payload(['discount' => 500_000]), $edit)->assertForbidden();
        $this->assertDatabaseCount('quotes', 0);
        $this->postJson('/api/v1/admin/quotes', $this->payload(), $edit)->assertCreated();

        $quote = $this->quote(['discount' => 1_000_000, 'phone' => '09120000001']);
        $lines = [['description' => 'جلومبلی', 'dimensions' => '150×90×35', 'color' => 'گردو', 'quantity' => 3, 'unit_price' => 10_000_000]];

        // Editing lines with the discount as it was is fine; changing or dropping it is not.
        $this->putJson("/api/v1/admin/quotes/{$quote->id}", $this->payload(['phone' => '09120000001', 'discount' => 1_000_000, 'lines' => $lines]), $edit)->assertOk();
        $this->putJson("/api/v1/admin/quotes/{$quote->id}", $this->payload(['phone' => '09120000001', 'discount' => 2_000_000, 'lines' => $lines]), $edit)->assertForbidden();
        $this->putJson("/api/v1/admin/quotes/{$quote->id}", $this->payload(['phone' => '09120000001', 'lines' => $lines]), $edit)->assertForbidden();
        $this->assertSame(1_000_000, (int) $quote->fresh()->discount);

        $this->putJson("/api/v1/admin/quotes/{$quote->id}", $this->payload(['phone' => '09120000001', 'discount' => 2_000_000, 'lines' => $lines]), $this->with('quotes.edit', 'quotes.discount'))->assertOk();
        $this->assertSame(2_000_000, (int) $quote->fresh()->discount);
    }

    public function test_the_first_payment_needs_quotes_convert_but_later_ones_do_not()
    {
        $quote = $this->quote();
        $url = "/api/v1/admin/quotes/{$quote->id}/payments";
        $pay = ['amount' => 5_000_000, 'method' => 'CASH', 'paid_at' => '2026-12-01'];
        $cashier = $this->with('payments.record', 'quotes.view');

        $this->postJson($url, $pay, $cashier)->assertForbidden();
        $this->assertNull($quote->fresh()->order_id);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('payments', 0);

        $this->postJson($url, $pay, $this->with('payments.record', 'quotes.convert'))->assertCreated();
        $this->assertNotNull($quote->fresh()->order_id);

        $this->postJson($url, $pay, $cashier)->assertCreated();
    }
}
