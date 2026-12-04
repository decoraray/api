<?php

namespace Tests\Feature\Variations;

use App\Models\Product;
use App\Models\ProductDesign;
use App\Models\User;
use App\Services\Costing\VariationEstimate;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;

class DesignReviewPricesTest extends VariationTestCase
{
    /** A draft awaiting review, with an ام‌دی‌اف variation priced `$price` (suggestion 6,750,000). */
    private function draft(int $price, ?Product $product = null): ProductDesign
    {
        $design = $this->unit($product);
        $design->forceFill(['draft_template' => 'low_unit', 'draft_params' => []])->save();
        $this->variationOf($design, $this->material('ام‌دی‌اف ' . uniqid(), $this->body16()), ['price' => $price, 'size' => '220']);

        return $design;
    }

    private function row(array $headers, ProductDesign $design): array
    {
        return collect($this->getJson('/api/v1/admin/designs/review', $headers)->assertStatus(200)->json('data'))->firstWhere('id', $design->id);
    }

    public function test_the_owner_sees_site_price_against_suggestion()
    {
        $design = $this->draft(6_500_000);

        $prices = $this->row($this->header('SuperAdmin'), $design)['prices'];

        $this->assertFalse($prices['incomplete']);
        $this->assertCount(1, $prices['variations']);
        $this->assertSame(
            ['size' => '220', 'suggested_price' => 6_750_000, 'price' => 6_500_000, 'below' => true],
            array_intersect_key($prices['variations'][0], array_flip(['size', 'suggested_price', 'price', 'below'])),
        );
        $this->assertNotEmpty($prices['variations'][0]['material']);
    }

    public function test_a_price_at_or_above_the_suggestion_is_not_below()
    {
        $design = $this->draft(7_000_000);

        $this->assertFalse($this->row($this->header('SuperAdmin'), $design)['prices']['variations'][0]['below']);
    }

    public function test_the_workshop_gets_no_prices_key()
    {
        $design = $this->draft(6_500_000);

        $row = $this->row($this->header('Technic'), $design);

        $this->assertArrayNotHasKey('prices', $row);
        $this->assertStringNotContainsString('suggested_price', json_encode($row));
    }

    public function test_costs_view_without_prices_view_leaves_out_the_site_price()
    {
        $design = $this->draft(6_500_000);
        $user = User::factory()->create();
        $user->givePermissionTo(['production.view', 'costs.view']);

        $variation = $this->row($this->header($user), $design)['prices']['variations'][0];

        $this->assertSame(6_750_000, $variation['suggested_price']);
        $this->assertArrayNotHasKey('price', $variation);
        $this->assertArrayNotHasKey('below', $variation);
    }

    public function test_ids_only_is_unchanged()
    {
        $design = $this->draft(6_500_000);

        $this->getJson('/api/v1/admin/designs/review?ids_only=1', $this->header('SuperAdmin'))->assertStatus(200)
            ->assertExactJson(['ids' => [$design->id], 'total' => 1]);
    }

    public function test_costing_many_designs_uses_a_fixed_number_of_queries()
    {
        $count = function (int $designs): int {
            $ids = [];
            for ($i = 0; $i < $designs; $i++) {
                $ids[] = $this->draft(6_500_000, Product::factory()->create(['title' => 'P' . uniqid(), 'active' => true]))->id;
            }
            // One run first, so settings read once and kept in a cache are not counted.
            app(VariationEstimate::class)->forDesigns(ProductDesign::whereIn('id', $ids)->get());
            $page = ProductDesign::whereIn('id', $ids)->get();

            DB::flushQueryLog();
            DB::enableQueryLog();
            $rows = app(VariationEstimate::class)->forDesigns($page);
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();
            $this->assertCount($designs, $rows);

            return $queries;
        };

        $two = $count(2);
        $six = $count(6);

        $this->assertSame($two, $six, "forDesigns ran {$two} queries for 2 designs but {$six} for 6");
    }
}
