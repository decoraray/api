<?php

namespace Tests\Feature\Variations;

use App\Models\Product;
use App\Models\ProductDesign;
use App\Models\User;
use App\Models\Variation;
use App\Services\Costing\DesignPricing;
use Spatie\Activitylog\Models\Activity;

class DesignPricingApiTest extends VariationTestCase
{
    private function withPermissions(string ...$permissions): array
    {
        $user = User::factory()->create();
        $user->givePermissionTo($permissions);

        return $this->header($user);
    }

    /** One design shared by an ام‌دی‌اف variation (6,750,000 suggested) and a هایگلاس one (9,000,000 now). */
    private function shared(): array
    {
        $design = $this->unit();
        $plain = $this->variationOf($design, $this->material('ام‌دی‌اف', $this->body16()));
        $gloss = $this->variationOf($design, $this->material('هایگلاس', $this->gloss()), ['price' => 9_000_000]);

        return [$design, $plain, $gloss];
    }

    private function suggested(array $headers, Variation $variation): int
    {
        return $this->getJson("/api/v1/admin/variations/{$variation->id}/cost", $headers)->json('data.suggested_price');
    }

    public function test_rows_list_each_variation_with_price_and_suggestion()
    {
        [$design, $plain, $gloss] = $this->shared();

        $rows = collect($this->getJson("/api/v1/admin/designs/{$design->id}/variation-prices", $this->header('SuperAdmin'))
            ->assertStatus(200)->json('data'))->keyBy('variation.id');

        $this->assertSame([$plain->id, $gloss->id], $rows->keys()->all());
        $this->assertSame(7_000_000, $rows[$plain->id]['price']);
        $this->assertSame(6_750_000, $rows[$plain->id]['suggested_price']);
        $this->assertSame('هایگلاس', $rows[$gloss->id]['material']['name']);
        $this->assertGreaterThan($rows[$plain->id]['suggested_price'], $rows[$gloss->id]['suggested_price']);
    }

    public function test_rows_need_costs_view_and_hide_prices_without_prices_view()
    {
        [$design] = $this->shared();
        $url = "/api/v1/admin/designs/{$design->id}/variation-prices";

        $this->getJson($url, $this->withPermissions('catalog.view', 'prices.view', 'production.view'))->assertStatus(403);
        $this->getJson($url, $this->header('Sales'))->assertStatus(403);

        $rows = $this->getJson($url, $this->withPermissions('costs.view'))->assertStatus(200)->json('data');
        $this->assertArrayNotHasKey('price', $rows[0]);
        $this->assertArrayNotHasKey('margin', $rows[0]);
        $this->assertArrayHasKey('suggested_price', $rows[0]);
    }

    public function test_approve_and_apply_two_of_three_audits_each_change()
    {
        [$design, $plain, $gloss] = $this->shared();
        $third = $this->variationOf($design, $this->material('رزین', $this->body16()), ['price' => 1_000_000]);
        $owner = $this->header('SuperAdmin');
        $suggested = $this->suggested($owner, $gloss);

        $r = $this->postJson("/api/v1/admin/designs/{$design->id}/apply-suggested-prices", ['variation_ids' => [$plain->id, $gloss->id], 'approve' => true], $owner)
            ->assertStatus(200)
            ->assertJsonPath('design.approved', true)
            ->assertJsonPath('skipped', []);

        $this->assertEquals([
            ['variation_id' => $plain->id, 'from' => 7_000_000, 'to' => 6_750_000],
            ['variation_id' => $gloss->id, 'from' => 9_000_000, 'to' => $suggested],
        ], $r->json('applied'));
        $this->assertTrue($design->fresh()->isApproved());
        $this->assertEquals(6_750_000, $plain->fresh()->price);
        $this->assertEquals($suggested, $gloss->fresh()->price);
        $this->assertEquals(1_000_000, $third->fresh()->price);

        $log = Activity::where('subject_type', Variation::class)->where('subject_id', $plain->id)->latest('id')->first();
        $this->assertEquals([7_000_000, 6_750_000], [$log->properties['old']['price'], $log->properties['attributes']['price']]);
    }

    public function test_approving_with_nothing_chosen_changes_no_price()
    {
        [$design, $plain] = $this->shared();

        $this->postJson("/api/v1/admin/designs/{$design->id}/apply-suggested-prices", ['variation_ids' => [], 'approve' => true], $this->header('SuperAdmin'))
            ->assertStatus(200)->assertJsonPath('applied', []);

        $this->assertTrue($design->fresh()->isApproved());
        $this->assertEquals(7_000_000, $plain->fresh()->price);
    }

    public function test_a_variation_of_another_design_is_refused_and_nothing_changes()
    {
        [$design, $plain] = $this->shared();
        $other = $this->variationOf($this->unit(Product::factory()->create(['title' => 'OTHER', 'active' => true])), $this->material('دیگر', $this->body16()));

        $this->postJson("/api/v1/admin/designs/{$design->id}/apply-suggested-prices", ['variation_ids' => [$plain->id, $other->id], 'approve' => true], $this->header('SuperAdmin'))
            ->assertStatus(422)->assertJsonValidationErrors('variation_ids');

        $this->assertFalse($design->fresh()->isApproved());
        $this->assertEquals(7_000_000, $plain->fresh()->price);
        $this->assertEquals(7_000_000, $other->fresh()->price);
    }

    public function test_a_variation_without_a_suggestion_is_skipped_and_reported()
    {
        [$design, $plain] = $this->shared();
        $bare = $this->design(Product::factory()->create(['title' => 'BARE', 'active' => true]));
        $empty = $this->variationOf($bare, null, ['price' => 500]);

        $this->postJson("/api/v1/admin/designs/{$bare->id}/apply-suggested-prices", ['variation_ids' => [$empty->id], 'approve' => false], $this->header('SuperAdmin'))
            ->assertStatus(200)->assertJsonPath('applied', [])->assertJsonPath('skipped.0.variation_id', $empty->id)
            ->assertJsonPath('skipped.0.reason', 'no_suggestion');
        $this->assertEquals(500, $empty->fresh()->price);

        // The others in the same request are still applied.
        $this->postJson("/api/v1/admin/designs/{$design->id}/apply-suggested-prices", ['variation_ids' => [$plain->id], 'approve' => false], $this->header('SuperAdmin'))
            ->assertStatus(200);
        $this->assertEquals(6_750_000, $plain->fresh()->price);
    }

    public function test_prices_only_keeps_an_existing_approval()
    {
        [$design, $plain] = $this->shared();
        $approver = User::factory()->create();
        app(\App\Services\Production\DesignService::class)->setApproved($design, true, $approver);
        $at = $design->fresh()->approved_at;

        $this->postJson("/api/v1/admin/designs/{$design->id}/apply-suggested-prices", ['variation_ids' => [$plain->id], 'approve' => false], $this->header('SuperAdmin'))
            ->assertStatus(200);
        $this->postJson("/api/v1/admin/designs/{$design->id}/apply-suggested-prices", ['variation_ids' => [$plain->id], 'approve' => true], $this->header('SuperAdmin'))
            ->assertStatus(200)->assertJsonPath('applied.0.from', 6_750_000)->assertJsonPath('applied.0.to', 6_750_000);

        $fresh = $design->fresh();
        $this->assertTrue($at->equalTo($fresh->approved_at));
        $this->assertSame($approver->id, (int) $fresh->approved_by);
    }

    public function test_approving_needs_designs_approve_but_pricing_does_not()
    {
        [$design, $plain] = $this->shared();
        $editor = $this->withPermissions('designs.push-prices', 'costs.view');
        $url = "/api/v1/admin/designs/{$design->id}/apply-suggested-prices";

        $this->postJson($url, ['variation_ids' => [$plain->id], 'approve' => true], $editor)->assertStatus(403);
        $this->assertFalse($design->fresh()->isApproved());
        $this->assertEquals(7_000_000, $plain->fresh()->price);

        $this->postJson($url, ['variation_ids' => [$plain->id], 'approve' => false], $editor)->assertStatus(200);
        $this->assertEquals(6_750_000, $plain->fresh()->price);
        $this->assertFalse($design->fresh()->isApproved());
    }

    public function test_pricing_is_refused_without_push_prices_and_costs_view()
    {
        [$design, $plain] = $this->shared();
        $url = "/api/v1/admin/designs/{$design->id}/apply-suggested-prices";
        $body = ['variation_ids' => [$plain->id], 'approve' => false];

        $this->postJson($url, $body, $this->header('Sales'))->assertStatus(403);
        $this->postJson($url, $body, $this->withPermissions('designs.approve', 'costs.view'))->assertStatus(403);
        $this->postJson($url, $body, $this->withPermissions('designs.approve', 'designs.push-prices'))->assertStatus(403);
        // Being allowed to edit prices is not enough to push suggested ones.
        $this->postJson($url, $body, $this->withPermissions('prices.edit', 'products.edit', 'costs.view'))->assertStatus(403);
        $this->assertEquals(7_000_000, $plain->fresh()->price);
    }

    public function test_the_body_is_validated()
    {
        [$design] = $this->shared();
        $url = "/api/v1/admin/designs/{$design->id}/apply-suggested-prices";
        $owner = $this->header('SuperAdmin');

        $this->postJson($url, ['approve' => true], $owner)->assertStatus(422)->assertJsonValidationErrors('variation_ids');
        $this->postJson($url, ['variation_ids' => [1, 1], 'approve' => true], $owner)->assertStatus(422);
        $this->postJson($url, ['variation_ids' => []], $owner)->assertStatus(422)->assertJsonValidationErrors('approve');
    }

    public function test_each_variation_takes_its_chosen_price()
    {
        [$design, $plain, $gloss] = $this->shared();
        $typed = $this->variationOf($design, $this->material('رزین', $this->body16()));
        $own = $this->variationOf($design, $this->material('گلاس دو', $this->gloss()));
        $owner = $this->header('SuperAdmin');
        $designPrice = $this->getJson("/api/v1/admin/designs/{$design->id}/variation-prices", $owner)->json('design_price');
        $listed = $this->getJson("/api/v1/admin/products/{$design->product_id}/designs", $owner)->json('data.0.suggested_price');
        $this->assertSame($listed, $designPrice);
        $ownPrice = $this->suggested($owner, $own);
        $this->assertNotSame($designPrice, $ownPrice);

        $this->postJson("/api/v1/admin/designs/{$design->id}/apply-suggested-prices", [
            'variation_ids' => [$gloss->id, $typed->id, $own->id], 'approve' => false,
            'choices' => [
                ['variation_id' => $gloss->id, 'source' => 'design'],
                ['variation_id' => $typed->id, 'source' => 'custom', 'price' => 8_123_000],
            ],
        ], $owner)->assertStatus(200)->assertJsonCount(3, 'applied');

        $this->assertEquals($designPrice, $gloss->fresh()->price);
        $this->assertEquals(8_123_000, $typed->fresh()->price);
        $this->assertEquals($ownPrice, $own->fresh()->price);
        $this->assertEquals(7_000_000, $plain->fresh()->price);
        $log = Activity::where('subject_type', Variation::class)->where('subject_id', $typed->id)->latest('id')->first();
        $this->assertEquals([7_000_000, 8_123_000], [$log->properties['old']['price'], $log->properties['attributes']['price']]);
    }

    public function test_a_typed_price_needs_prices_edit_but_the_design_price_does_not()
    {
        [$design, $plain, $gloss] = $this->shared();
        $url = "/api/v1/admin/designs/{$design->id}/apply-suggested-prices";
        $body = fn (array $choice) => ['variation_ids' => [$gloss->id], 'approve' => false, 'choices' => [['variation_id' => $gloss->id] + $choice]];
        $pusher = $this->withPermissions('designs.push-prices', 'costs.view');

        $this->postJson($url, $body(['source' => 'custom', 'price' => 5_000_000]), $pusher)->assertStatus(403);
        $this->assertEquals(9_000_000, $gloss->fresh()->price);
        $this->postJson($url, $body(['source' => 'design']), $pusher)->assertStatus(200);
        $this->assertNotEquals(9_000_000, $gloss->fresh()->price);
        $this->postJson($url, $body(['source' => 'custom', 'price' => 5_000_000]), $this->withPermissions('designs.push-prices', 'costs.view', 'prices.edit'))->assertStatus(200);
        $this->assertEquals(5_000_000, $gloss->fresh()->price);
    }

    public function test_choices_are_validated_and_nothing_changes()
    {
        [$design, $plain, $gloss] = $this->shared();
        $url = "/api/v1/admin/designs/{$design->id}/apply-suggested-prices";
        $owner = $this->header('SuperAdmin');
        $bad = [
            ['variation_id' => $plain->id, 'source' => 'custom'],
            ['variation_id' => $plain->id, 'source' => 'custom', 'price' => 0],
            ['variation_id' => $plain->id, 'source' => 'custom', 'price' => 1.5],
            ['variation_id' => $plain->id, 'source' => 'other'],
            ['variation_id' => $gloss->id, 'source' => 'design'],
        ];
        foreach ($bad as $choice) {
            $this->postJson($url, ['variation_ids' => [$plain->id], 'approve' => true, 'choices' => [$choice]], $owner)->assertStatus(422);
        }
        $this->assertEquals(7_000_000, $plain->fresh()->price);
        $this->assertFalse($design->fresh()->isApproved());
    }

    public function test_a_typed_price_works_without_a_suggestion_and_a_missing_design_price_is_skipped()
    {
        $bare = $this->design(Product::factory()->create(['title' => 'BARE', 'active' => true]));
        $a = $this->variationOf($bare, null, ['price' => 500]);
        $b = $this->variationOf($bare, null, ['price' => 500]);

        $this->postJson("/api/v1/admin/designs/{$bare->id}/apply-suggested-prices", [
            'variation_ids' => [$a->id, $b->id], 'approve' => false,
            'choices' => [['variation_id' => $a->id, 'source' => 'custom', 'price' => 900], ['variation_id' => $b->id, 'source' => 'design']],
        ], $this->header('SuperAdmin'))->assertStatus(200)->assertJsonPath('skipped.0.variation_id', $b->id);

        $this->assertEquals([900, 500], [$a->fresh()->price, $b->fresh()->price]);
    }

    public function test_the_approval_rolls_back_when_a_price_cannot_be_saved()
    {
        [$design, $plain] = $this->shared();
        Variation::updating(fn () => throw new \RuntimeException('boom'));

        try {
            app(DesignPricing::class)->apply($design, [$plain->id], true, User::factory()->create());
            $this->fail('expected the price update to fail');
        } catch (\RuntimeException) {
        }

        $this->assertFalse($design->fresh()->isApproved());
        $this->assertEquals(7_000_000, $plain->fresh()->price);
    }
}
