<?php

namespace Tests\Feature\Shop;

use App\Models\Category;
use App\Models\Deal;
use App\Models\Product;
use App\Models\Variation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LowestPriceTest extends TestCase
{
    use RefreshDatabase;

    private function product(array $prices): Product
    {
        $product = Product::factory()->create(['active' => 1]);
        $product->categories()->attach(Category::factory()->create());
        foreach ($prices as $price) {
            Variation::factory()->create(['product_id' => $product->id, 'price' => $price]);
        }

        return $product;
    }

    public function test_list_and_product_page_show_the_lowest_active_price()
    {
        $product = $this->product([3000000, 1000000, 0]);
        Variation::factory()->create(['product_id' => $product->id, 'price' => 500000, 'active' => false]);

        $this->getJson('/api/v1/products?probe=lowest')->assertOk()
            ->assertJsonPath('data.0.price', 1000000)
            ->assertJsonPath('data.0.old_price', 1000000);

        $this->getJson("/api/v1/products/{$product->slug}")->assertOk()
            ->assertJsonPath('price', 1000000)
            ->assertJsonPath('old_price', 1000000);
    }

    public function test_deal_is_taken_off_the_lowest_price()
    {
        $product = $this->product([3000000, 1000000]);
        $deal = Deal::create(['slug' => 'd', 'description' => 'd', 'discount' => 20, 'active' => 1]);
        Product::whereKey($product->id)->update(['deal_id' => $deal->id]);

        $this->getJson('/api/v1/products?probe=deal')->assertOk()
            ->assertJsonPath('data.0.price', 800000)
            ->assertJsonPath('data.0.old_price', 1000000);
    }

    public function test_price_sort_follows_the_lowest_price()
    {
        // The wide-range product has the lower minimum but the higher average.
        $wide = $this->product([1000000, 9000000]);
        $narrow = $this->product([2000000, 3000000]);

        $ids = fn (string $sort) => collect($this->getJson("/api/v1/products?sort={$sort}")->assertOk()->json('data'))->pluck('id')->all();

        $this->assertSame([$wide->id, $narrow->id], $ids('price_asc'));
        $this->assertSame([$narrow->id, $wide->id], $ids('price_desc'));
    }
}
