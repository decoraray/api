<?php

namespace Tests\Feature\Admin;

use App\Models\CostAdder;
use App\Models\Product;
use App\Models\User;
use App\Services\Auth\AuthService;
use Tests\Feature\Variations\VariationTestCase;

class DesignerRoleTest extends VariationTestCase
{
    /** Every key under which a cost, a suggested price or a margin could be returned. */
    private const COST_KEYS = [
        'estimated_cost', 'suggested_price', 'margin', 'unit_cost', 'average_cost', 'stock_value', 'total_cost',
        'material_cost', 'adders_cost', 'cost', 'costs', 'last_cost', 'price_multiplier',
    ];

    private function designer(): User
    {
        $user = User::factory()->create();
        $user->assignRole('Designer');

        return $user;
    }

    private function assertNoCost(array $json, string $where): void
    {
        array_walk_recursive($json, function ($value, $key) use ($where) {
            $this->assertNotContains($key, self::COST_KEYS, "«{$key}» in {$where}");
        });
    }

    public function test_designer_has_exactly_its_grants_and_is_staff()
    {
        $user = $this->designer();

        $this->assertTrue($user->isStaff());
        $this->assertEqualsCanonicalizing(
            ['catalog.view', 'products.edit', 'products.delete', 'prices.edit', 'categories.manage', 'discounts.manage', 'prices.view', 'bom.manage', 'inventory.view'],
            $user->getAllPermissions()->pluck('name')->all(),
        );
        $this->assertFalse($user->can('costs.view'));
        $this->assertFalse($user->can('designs.approve'));
        $this->assertFalse($user->can('prices.wholesale'));
    }

    public function test_designer_renames_a_product_and_changes_a_part_of_its_design()
    {
        $design = $this->unit();
        $headers = $this->header($this->designer());

        $this->putJson("/api/v1/admin/products/{$design->product_id}", ['title' => 'میز تلویزیون جدید'] + $design->product->only(['description', 'active']), $headers)
            ->assertSuccessful();
        $this->assertSame('میز تلویزیون جدید', $design->product->fresh()->title);

        $parts = $this->getJson("/api/v1/admin/designs/{$design->id}", $headers)->assertStatus(200)->json('data');
        $this->assertNotEmpty($parts);
        $this->putJson("/api/v1/admin/designs/{$design->id}", ['name' => 'طرح تازه'], $headers)->assertStatus(200);
        $this->assertSame('طرح تازه', $design->fresh()->name);
    }

    public function test_designer_cannot_approve_see_costs_or_open_the_office()
    {
        $design = $this->unit();
        $variation = $this->variationOf($design, $this->material('ام‌دی‌اف', $this->body16()));
        $headers = $this->header($this->designer());

        $this->postJson("/api/v1/admin/designs/{$design->id}/approval", [], $headers)->assertStatus(403);
        $this->assertFalse($design->fresh()->isApproved());
        $this->getJson("/api/v1/admin/variations/{$variation->id}/cost", $headers)->assertStatus(403);
        $this->getJson("/api/v1/admin/products/{$design->product_id}/variation-costs", $headers)->assertStatus(403);
        $this->postJson("/api/v1/admin/variations/{$variation->id}/apply-suggested-price", [], $headers)->assertStatus(403);
        $this->getJson('/api/v1/admin/reports/order-profit?from=2026-11-01&to=2026-11-30', $headers)->assertStatus(403);
        $this->getJson('/api/v1/admin/reports/suggested-prices', $headers)->assertStatus(403);
        $this->getJson('/api/v1/admin/orders', $headers)->assertStatus(403);
        $this->getJson('/api/v1/admin/users', $headers)->assertStatus(403);
        $this->getJson('/api/v1/admin/staff', $headers)->assertStatus(403);
        $this->getJson('/api/v1/admin/audit-log', $headers)->assertStatus(403);
        $this->getJson('/api/v1/admin/dashboard/statistics', $headers)->assertStatus(403);
        $this->getJson('/api/v1/admin/work-orders', $headers)->assertStatus(403);
    }

    public function test_designer_sees_selling_prices()
    {
        $design = $this->unit();
        $this->variationOf($design, $this->material('ام‌دی‌اف', $this->body16()), ['price' => 7_000_000]);

        $r = $this->getJson('/api/v1/admin/products', $this->header($this->designer()))->assertStatus(200);

        $this->assertStringContainsString('7000000', json_encode($r->json()));
    }

    public function test_no_response_a_designer_can_reach_carries_a_cost()
    {
        $design = $this->unit();
        $variation = $this->variationOf($design, $this->material('ام‌دی‌اف', $this->body16()));
        $design->forceFill(['draft_template' => 'low_unit', 'draft_params' => []])->save();
        $adder = CostAdder::create(['name' => 'پرس وکیوم', 'group' => 'vacuum', 'basis' => 'service', 'unit' => 'square_metre', 'unit_cost' => 250_000, 'active' => true]);
        $item = $this->body16();
        $headers = $this->header($this->designer());
        $gets = [
            "designs/{$design->id}", "designs/{$design->id}/bom", "designs/{$design->id}/adders", "designs/{$design->id}/cutting-list",
            "products/{$design->product_id}/designs", "products/{$design->product_id}", 'designs/review', 'design-templates',
            'cost-adders', 'sheet-items', 'stock-items', "stock-items/{$item->id}", 'materials', 'products', "designs/{$design->id}/sheet",
        ];

        foreach ($gets as $path) {
            $r = $this->getJson("/api/v1/admin/{$path}", $headers);
            $this->assertContains($r->status(), [200, 404], "GET {$path} gave {$r->status()}");
            if ($r->status() === 200) {
                $this->assertNoCost($r->json(), "GET {$path}");
            }
        }

        $r = $this->postJson("/api/v1/admin/designs/{$design->id}/calculate", ['parts' => [], 'lines' => [], 'adders' => [['cost_adder_id' => $adder->id, 'quantity' => 1]]], $headers)->assertStatus(200);
        $this->assertNoCost($r->json(), 'POST calculate');
        $this->assertArrayNotHasKey('costs', $r->json());
        $this->assertNotNull($variation);
    }

    public function test_the_owner_can_give_someone_the_designer_role()
    {
        $owner = User::factory()->create();
        $owner->assignRole('SuperAdmin');
        $staff = User::factory()->create();
        $staff->assignRole('Sales');

        $this->patchJson("/api/v1/admin/staff/{$staff->id}", ['role' => 'Designer', 'password' => 'new-secret-1'], ['Authorization' => 'Bearer ' . AuthService::createToken($owner)])
            ->assertStatus(200);

        $this->assertSame(['Designer'], $staff->fresh()->getRoleNames()->all());
        // The next request is checked against Designer's grants without signing in again.
        $this->getJson('/api/v1/admin/orders', ['Authorization' => 'Bearer ' . AuthService::createToken($staff->fresh())])->assertStatus(403);
        $this->getJson('/api/v1/admin/products', ['Authorization' => 'Bearer ' . AuthService::createToken($staff->fresh())])->assertStatus(200);
    }

    public function test_a_new_designer_can_be_created_from_the_staff_screen()
    {
        $owner = User::factory()->create();
        $owner->assignRole('SuperAdmin');

        $this->postJson('/api/v1/admin/staff', ['name' => 'طراح', 'surname' => 'نمونه', 'phone' => '09120000099', 'email' => 'designer-sample@example.test', 'password' => 'sample-pass-1', 'role' => 'Designer'], ['Authorization' => 'Bearer ' . AuthService::createToken($owner)])
            ->assertSuccessful();

        $this->assertTrue(User::where('phone', '09120000099')->first()->hasRole('Designer'));
    }
}
