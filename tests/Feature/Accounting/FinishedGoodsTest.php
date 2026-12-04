<?php

namespace Tests\Feature\Accounting;

use App\Enums\FinishedGoodsReason;
use App\Models\Product;
use App\Models\Variation;
use App\Models\VariationStockMovement;
use App\Services\Inventory\FinishedGoodsService;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Inventory\InventoryTestCase;

class FinishedGoodsTest extends InventoryTestCase
{
    private function variation(array $attributes = []): Variation
    {
        return Variation::factory()->create($attributes + ['product_id' => Product::factory()->create(['title' => 'میز DAMTV220'])->id, 'price' => 7_000_000, 'stock' => 10]);
    }

    private function record(Variation $variation, string $reason, int $quantity, $headers = null, ?string $note = null)
    {
        return $this->postJson("/api/v1/admin/variations/{$variation->id}/stock-movements", ['reason' => $reason, 'quantity' => $quantity, 'note' => $note], $headers ?? $this->header('Accounting'));
    }

    // --- service ---------------------------------------------------------------------

    public function test_produced_adds_and_a_count_stores_the_difference()
    {
        $service = app(FinishedGoodsService::class);
        $variation = $this->variation();
        $this->assertSame(0, (int) $variation->fresh()->on_hand);

        $service->record($variation, FinishedGoodsReason::PRODUCED, 5, null, null);
        $this->assertSame(5, (int) $variation->fresh()->on_hand);

        $count = $service->record($variation, FinishedGoodsReason::COUNT, 4, 'شمارش آخر ماه', null);
        $this->assertSame(4, (int) $variation->fresh()->on_hand);
        $this->assertSame(-1, $count->quantity);
        $this->assertSame(4, $count->balance_after);
    }

    public function test_selling_more_than_is_on_hand_changes_nothing()
    {
        $service = app(FinishedGoodsService::class);
        $variation = $this->variation();
        $service->record($variation, FinishedGoodsReason::PRODUCED, 1, null, null);

        try {
            $service->record($variation, FinishedGoodsReason::SOLD, -2, null, null);
            $this->fail('expected a validation error');
        } catch (ValidationException) {
        }

        $this->assertSame(1, (int) $variation->fresh()->on_hand);
        $this->assertSame(1, VariationStockMovement::count());
    }

    // --- recording over the api ----------------------------------------------------------

    public function test_producing_never_touches_the_storefront_stock()
    {
        $variation = $this->variation(['stock' => 10]);

        $this->record($variation, 'produced', 2)->assertStatus(201)
            ->assertJsonPath('data.balance_after', 2)->assertJsonPath('data.reason_label', 'تولید')->assertJsonPath('data.variation_id', $variation->id);

        $fresh = $variation->fresh();
        $this->assertSame(2, (int) $fresh->on_hand);
        $this->assertSame(10, (int) $fresh->stock);
    }

    public function test_a_count_sets_the_quantity_and_the_history_lists_newest_first()
    {
        $variation = $this->variation();
        $this->record($variation, 'produced', 5)->assertStatus(201);
        $this->record($variation, 'count', 4, null, 'شمارش')->assertStatus(201)->assertJsonPath('data.quantity', -1);

        $r = $this->getJson("/api/v1/admin/variations/{$variation->id}/stock-movements", $this->header('Warehouse'))->assertStatus(200);

        $this->assertSame(4, $r->json('on_hand'));
        $this->assertSame(['count', 'produced'], array_column($r->json('data'), 'reason'));
        $this->assertSame('شمارش', $r->json('data.0.note'));
    }

    public function test_a_negative_result_is_refused()
    {
        $variation = $this->variation();
        $this->record($variation, 'produced', 1)->assertStatus(201);

        $this->record($variation, 'sold', -2)->assertStatus(422)->assertJsonValidationErrors('quantity');

        $this->assertSame(1, (int) $variation->fresh()->on_hand);
    }

    public function test_quantity_rules_per_reason()
    {
        $variation = $this->variation();

        $this->record($variation, 'count', -1)->assertStatus(422)->assertJsonValidationErrors('quantity');
        $this->record($variation, 'produced', 0)->assertStatus(422)->assertJsonValidationErrors('quantity');
        $this->record($variation, 'sold', 0)->assertStatus(422);
        $this->record($variation, 'count', 0)->assertStatus(201);
        $this->postJson("/api/v1/admin/variations/{$variation->id}/stock-movements", ['reason' => 'stolen', 'quantity' => 1], $this->header('Accounting'))->assertStatus(422)->assertJsonValidationErrors('reason');
    }

    public function test_only_inventory_manage_records_and_inventory_view_reads()
    {
        $variation = $this->variation();

        foreach (['Sales', 'Catalog', 'Purchasing', 'Technic'] as $role) {
            $this->record($variation, 'produced', 1, $this->header($role))->assertStatus(403);
        }
        $this->getJson('/api/v1/admin/finished-goods', $this->header('Sales'))->assertStatus(403);
        $this->getJson('/api/v1/admin/finished-goods', $this->header('Technic'))->assertStatus(200);
        $this->record($variation, 'produced', 1, $this->header('Warehouse'))->assertStatus(201);
        $this->assertSame(1, (int) $variation->fresh()->on_hand);
    }

    // --- listing -----------------------------------------------------------------------

    public function test_listing_filters_to_what_is_on_hand_and_searches_by_product()
    {
        $desk = $this->variation();
        $this->variation(['product_id' => Product::factory()->create(['title' => 'کمد DAKL01'])->id]);
        $this->record($desk, 'produced', 3)->assertStatus(201);
        $headers = $this->header('Warehouse');

        $all = $this->getJson('/api/v1/admin/finished-goods', $headers)->assertStatus(200);
        $this->assertSame(2, $all->json('meta.total'));

        $onHand = $this->getJson('/api/v1/admin/finished-goods?on_hand=1', $headers)->json('data');
        $this->assertSame([[$desk->id, 3]], array_map(fn ($r) => [$r['id'], $r['on_hand']], $onHand));

        $found = $this->getJson('/api/v1/admin/finished-goods?search=DAKL01', $headers)->json('data');
        $this->assertCount(1, $found);
        $this->assertSame('کمد DAKL01', $found[0]['product']['title']);
    }

    public function test_the_selling_price_needs_prices_view()
    {
        $this->variation();

        $warehouse = $this->getJson('/api/v1/admin/finished-goods', $this->header('Warehouse'))->json('data.0');
        $accounting = $this->getJson('/api/v1/admin/finished-goods', $this->header('Accounting'))->json('data.0');

        $this->assertArrayNotHasKey('price', $warehouse);
        $this->assertSame(7_000_000, $accounting['price']);
    }
}
