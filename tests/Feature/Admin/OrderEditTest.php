<?php

namespace Tests\Feature\Admin;

use App\Enums\OrderStatus;
use App\Models\Item;
use App\Models\Order;
use App\Models\OrderItemImage;
use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Concerns\CreatesStaffOrders;
use Tests\TestCase;

class OrderEditTest extends TestCase
{
    use CreatesStaffOrders;
    use RefreshDatabase;

    private function websiteOrder(OrderStatus $status): Order
    {
        return Order::factory()->create(['status' => $status->value, 'source' => 'site', 'address' => 'قدیمی', 'phone' => '9120000000']);
    }

    private function putDetails(Order $order, array $over = [], string $role = 'Sales')
    {
        return $this->putJson("/api/v1/admin/orders/{$order->uuid}/details", $over + [
            'address' => 'کرج، خیابان بهشتی',
            'city' => 'کرج',
            'county' => null,
            'postal_code' => '3111111111',
            'phone' => $order->phone,
            'description' => 'زنگ دوم',
        ], $this->authFor($role));
    }

    // --- delivery details -------------------------------------------------------

    public function test_website_order_in_production_takes_a_new_address()
    {
        $order = $this->websiteOrder(OrderStatus::CUTTING);

        $this->putDetails($order)->assertOk()
            ->assertJsonPath('data.address', 'کرج، خیابان بهشتی')
            ->assertJsonPath('data.postal_code', '3111111111');

        $this->assertSame(['کرج', '', 'زنگ دوم'], array_values($order->fresh()->only(['city', 'county', 'description'])));
        $this->getJson("/api/v1/admin/orders/uuid/{$order->uuid}", $this->authFor('Sales'))->assertJsonPath('data.address', 'کرج، خیابان بهشتی');
    }

    public function test_a_shipped_order_is_refused()
    {
        foreach ([OrderStatus::SHIPPING, OrderStatus::DELIVERED, OrderStatus::RETURNED, OrderStatus::CANCELED] as $status) {
            $order = $this->websiteOrder($status);

            $this->putDetails($order)->assertStatus(422)->assertJsonValidationErrors('order');
            $this->assertSame('قدیمی', $order->fresh()->address);
        }
    }

    public function test_a_new_phone_number_must_be_valid()
    {
        $order = $this->websiteOrder(OrderStatus::PAID);

        $this->putDetails($order, ['phone' => '123'])->assertStatus(422)->assertJsonValidationErrors('phone');
        $this->putDetails($order, ['phone' => '۰۲۱۸۸۸۸۸۸۸۸'])->assertOk()->assertJsonPath('data.phone', '02188888888');
    }

    public function test_technic_may_not_edit_details_or_lines()
    {
        $order = $this->staffOrder();

        $this->putDetails($order, [], 'Technic')->assertStatus(403);
        $this->putLines($order, $this->currentLines($order), [], 'Technic')->assertStatus(403);
    }

    public function test_detail_edits_are_audited_with_old_and_new_values()
    {
        $order = $this->websiteOrder(OrderStatus::PAID);

        $this->putDetails($order)->assertOk();

        $log = Activity::where('subject_type', Order::class)->where('subject_id', $order->id)->where('event', 'updated')->latest('id')->firstOrFail();
        $this->assertSame('قدیمی', $log->properties['old']['address']);
        $this->assertSame('کرج، خیابان بهشتی', $log->properties['attributes']['address']);
        $this->assertNotNull($log->causer_id);
    }

    // --- lines ------------------------------------------------------------------

    public function test_fixing_a_quantity_recomputes_the_total_and_is_audited()
    {
        $order = $this->staffOrder();
        $lines = $this->currentLines($order);
        $lines[0]['quantity'] = 3;

        $this->putLines($order, $lines)->assertOk()
            ->assertJsonPath('data.total', 3100000)
            ->assertJsonPath('data.shipping_amount', 100000)
            ->assertJsonPath('data.items_total', 3000000)
            ->assertJsonPath('data.can_edit_lines', true);

        $this->assertSame($lines[0]['id'], $order->items()->sole()->id);

        $log = Activity::where('description', 'order-lines-updated')->sole();
        $this->assertSame($order->id, $log->subject_id);
        $this->assertNotNull($log->causer_id);
        $this->assertStringContainsString('× 2', $log->properties['old']['lines']);
        $this->assertStringContainsString('× 3', $log->properties['attributes']['lines']);
        $this->assertArrayNotHasKey('shipping_price', $log->properties['attributes']);
    }

    public function test_an_unchanged_save_writes_no_audit_entry()
    {
        $order = $this->staffOrder();

        $this->putLines($order, $this->currentLines($order))->assertOk();

        $this->assertSame(0, Activity::where('description', 'order-lines-updated')->count());
    }

    public function test_lines_shipping_and_discount_are_replaced()
    {
        $order = $this->staffOrder();
        $lines = [['title' => 'آینه سفارشی', 'quantity' => 1, 'unit_price' => 4000000]];

        $this->putLines($order, $lines, ['shipping_price' => 200000, 'discount_amount' => 50000])->assertOk();

        $order->refresh();
        $this->assertSame([4200000, 50000], [(int) $order->total, (int) $order->discount_amount]);
        $item = $order->items()->sole();
        $this->assertSame(['آینه سفارشی', 'custom', null], [$item->title, $item->slug, $item->variation_id]);
    }

    public function test_a_website_order_is_refused()
    {
        $order = $this->websiteOrder(OrderStatus::CONFIRMED);

        $this->putLines($order, [['title' => 'x', 'quantity' => 1, 'unit_price' => 1]])->assertStatus(422)->assertJsonValidationErrors('order');
        $this->assertSame(0, Item::count());
    }

    public function test_an_order_past_the_editable_statuses_is_refused()
    {
        $order = $this->staffOrder();
        $order->update(['status' => OrderStatus::SHIPPING->value]);
        $lines = $this->currentLines($order);
        $lines[0]['quantity'] = 5;

        $this->putLines($order, $lines)->assertStatus(422)->assertJsonValidationErrors('order');
        $this->assertSame(2, (int) $order->items()->sole()->quantity);
    }

    public function test_the_payable_total_cannot_drop_below_what_was_paid()
    {
        $order = $this->staffOrder([
            'lines' => [['variation_id' => $this->variation()->id, 'quantity' => 3], ['title' => 'قاب', 'quantity' => 1, 'unit_price' => 1900000]],
            'payment' => ['amount' => 4000000, 'method' => 'CASH_RECEIVED'],
        ]);
        $lines = $this->currentLines($order);

        $this->putLines($order, [$lines[0]])->assertStatus(422)->assertJsonValidationErrors('lines');

        $this->assertSame(5000000, (int) $order->fresh()->total);
        $this->assertSame(2, $order->items()->count());
    }

    public function test_a_voided_payment_does_not_hold_the_total_up()
    {
        $order = $this->staffOrder(['payment' => ['amount' => 2000000, 'method' => 'CASH_RECEIVED']]);
        Payment::where('order_id', $order->id)->update(['status' => Payment::STATUS_VOID]);
        $lines = $this->currentLines($order);
        $lines[0]['quantity'] = 1;

        $this->putLines($order, $lines)->assertOk();
    }

    public function test_a_discount_above_the_order_value_is_refused()
    {
        $order = $this->staffOrder();

        $this->putLines($order, $this->currentLines($order), ['discount_amount' => 9000000])
            ->assertStatus(422)->assertJsonValidationErrors('discount_amount');
    }

    public function test_another_orders_line_or_a_repeated_one_is_refused()
    {
        $order = $this->staffOrder();
        $other = $this->staffOrder();
        $mine = $this->currentLines($order)[0];

        $this->putLines($order, [$this->currentLines($other)[0]])->assertStatus(422)->assertJsonValidationErrors('lines.0.id');
        $this->putLines($order, [$mine, $mine])->assertStatus(422)->assertJsonValidationErrors('lines.1.id');
        $this->assertSame(1, $order->items()->count());
    }

    public function test_images_follow_their_line()
    {
        Storage::fake('order-line-images');
        $order = $this->staffOrder();
        $kept = $order->items()->sole();
        $image = OrderItemImage::create([
            'item_id' => $kept->id, 'position' => 0, 'disk' => 'order-line-images', 'path' => 'a.jpg',
            'original_name' => 'a.jpg', 'mime' => 'image/jpeg', 'size' => 1,
        ]);
        Storage::disk('order-line-images')->put('a.jpg', 'x');
        $lines = $this->currentLines($order);
        $lines[0]['quantity'] = 4;

        $this->putLines($order, $lines)->assertOk()->assertJsonPath('data.items.0.images.0.id', $image->id);

        $this->putLines($order, [['title' => 'جایگزین', 'quantity' => 1, 'unit_price' => 1000]])->assertOk();

        $this->assertSame(0, OrderItemImage::count());
        Storage::disk('order-line-images')->assertMissing('a.jpg');
    }

    public function test_the_order_says_what_can_still_be_done_with_it()
    {
        $order = $this->staffOrder();
        $headers = $this->authFor('Sales');

        $this->getJson("/api/v1/admin/orders/{$order->id}", $headers)
            ->assertJsonPath('data.can_edit_details', true)
            ->assertJsonPath('data.can_edit_lines', true)
            ->assertJsonPath('data.lines_locked_reason', null)
            ->assertJsonPath('data.can_record_payment', true)
            ->assertJsonPath('data.shipping_amount', 100000)
            ->assertJsonPath('data.items.0.id', $order->items()->sole()->id);

        $order->update(['status' => OrderStatus::CANCELED->value]);

        $response = $this->getJson("/api/v1/admin/orders/{$order->id}", $headers)
            ->assertJsonPath('data.can_edit_details', false)
            ->assertJsonPath('data.can_edit_lines', false)
            ->assertJsonPath('data.can_record_payment', false);
        $this->assertNotEmpty($response->json('data.lines_locked_reason'));
    }
}
