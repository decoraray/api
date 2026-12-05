<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Models\Variation;
use App\Services\Auth\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RolePermissionApiTest extends TestCase
{
    use RefreshDatabase;

    private function as(string $role): array
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return ['Authorization' => 'Bearer ' . AuthService::createToken($user)];
    }

    private function held(string $role): array
    {
        return Role::findByName($role)->fresh()->permissions->pluck('name')->all();
    }

    public function test_the_owner_reads_the_matrix()
    {
        $j = $this->getJson('/api/v1/admin/roles/permissions', $this->as('SuperAdmin'))->assertOk()->json();

        $roles = collect($j['roles'])->keyBy('name');
        $this->assertSame(User::STAFF_ROLES, collect($j['roles'])->pluck('name')->all());
        $this->assertContains('quotes.edit', $roles['Sales']['permissions']);
        $this->assertSame('فروش', $roles['Sales']['label']);
        $this->assertFalse($roles['Sales']['locked']);

        $all = collect($j['groups'])->flatMap(fn ($g) => collect($g['permissions'])->pluck('name'))->all();
        $this->assertTrue($roles['SuperAdmin']['locked']);
        $this->assertEqualsCanonicalizing($all, $roles['SuperAdmin']['permissions']);
        $this->assertEquals('محصولات و قیمت‌ها', $j['groups'][0]['label']);
        $costs = collect($j['groups'])->flatMap(fn ($g) => $g['permissions'])->firstWhere('name', 'costs.view');
        $this->assertTrue($costs['sensitive']);
    }

    public function test_only_roles_manage_can_read_or_change()
    {
        foreach (['Sales', 'Accounting', 'Catalog', 'Admin'] as $role) {
            $h = $this->as($role);
            $this->getJson('/api/v1/admin/roles/permissions', $h)->assertForbidden();
            $this->putJson('/api/v1/admin/roles/Sales/permissions', ['permissions' => []], $h)->assertForbidden();
        }
        $this->assertContains('quotes.edit', $this->held('Sales'));

        $user = User::factory()->create();
        $user->givePermissionTo('roles.manage');
        $this->getJson('/api/v1/admin/roles/permissions', ['Authorization' => 'Bearer ' . AuthService::createToken($user)])->assertOk();
    }

    public function test_adding_a_permission_applies_on_the_next_request()
    {
        $sales = $this->as('Sales');
        $variation = Variation::factory()->create(['price' => 7_000_000]);
        $this->putJson("/api/v1/admin/variations/{$variation->id}", ['price' => 6_000_000], $sales)->assertForbidden();

        $new = array_merge($this->held('Sales'), ['products.edit', 'prices.edit']);
        $this->putJson('/api/v1/admin/roles/Sales/permissions', ['permissions' => $new], $this->as('SuperAdmin'))
            ->assertOk()->assertJsonPath('added', ['products.edit', 'prices.edit']);

        $this->putJson("/api/v1/admin/variations/{$variation->id}", ['price' => 6_000_000], $sales)->assertOk();
        $this->assertEquals(6_000_000, $variation->fresh()->price);
    }

    public function test_removing_one_permission_keeps_the_rest()
    {
        $sales = $this->as('Sales');
        $without = array_values(array_diff($this->held('Sales'), ['quotes.discount']));

        $this->putJson('/api/v1/admin/roles/Sales/permissions', ['permissions' => $without], $this->as('SuperAdmin'))
            ->assertOk()->assertJsonPath('removed', ['quotes.discount']);

        $this->assertNotContains('quotes.discount', $this->held('Sales'));
        $this->getJson('/api/v1/admin/quotes', $sales)->assertOk();
        $this->postJson('/api/v1/admin/quotes', [
            'customer_name' => 'علی', 'phone' => '09123456789', 'address' => 'تهران', 'shipping_mode' => 'on_delivery', 'discount' => 1000,
            'lines' => [['description' => 'x', 'quantity' => 1, 'unit_price' => 1_000_000]],
        ], $sales)->assertForbidden();
    }

    public function test_an_unknown_permission_is_rejected_and_nothing_changes()
    {
        $before = $this->held('Sales');

        $this->putJson('/api/v1/admin/roles/Sales/permissions', ['permissions' => ['quotes.edit', 'made.up']], $this->as('SuperAdmin'))
            ->assertStatus(422)->assertJsonValidationErrors('permissions.1');
        $this->putJson('/api/v1/admin/roles/Sales/permissions', [], $this->as('SuperAdmin'))->assertStatus(422);

        $this->assertEqualsCanonicalizing($before, $this->held('Sales'));
        $this->putJson('/api/v1/admin/roles/Nobody/permissions', ['permissions' => []], $this->as('SuperAdmin'))->assertNotFound();
    }

    public function test_super_admin_cannot_be_changed()
    {
        $this->putJson('/api/v1/admin/roles/SuperAdmin/permissions', ['permissions' => []], $this->as('SuperAdmin'))->assertStatus(422);
        $this->assertSame(0, Activity::where('log_name', 'roles')->count());
    }

    public function test_a_change_is_audited_with_what_was_added_and_removed_and_a_no_op_is_not()
    {
        $owner = User::factory()->create();
        $owner->assignRole('SuperAdmin');
        $h = ['Authorization' => 'Bearer ' . AuthService::createToken($owner)];

        $designer = $this->held('Designer');
        $new = array_values(array_diff($designer, ['products.delete']));
        $new[] = 'orders.view';

        $this->putJson('/api/v1/admin/roles/Designer/permissions', ['permissions' => $new], $h)->assertOk();
        $this->putJson('/api/v1/admin/roles/Designer/permissions', ['permissions' => $new], $h)->assertOk()->assertJsonPath('added', []);

        $entries = Activity::where('log_name', 'roles')->get();
        $this->assertCount(1, $entries);
        $e = $entries->first();
        $this->assertSame('permissions_changed', $e->event);
        $this->assertSame($owner->id, $e->causer_id);
        $this->assertSame(Role::findByName('Designer')->id, (int) $e->subject_id);
        $this->assertSame(['orders.view'], $e->properties['added']);
        $this->assertSame(['products.delete'], $e->properties['removed']);
        $this->assertContains('products.delete', $e->properties['old']['permissions']);
        $this->assertNotContains('products.delete', $e->properties['attributes']['permissions']);
    }
}
