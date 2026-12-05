<?php

namespace Tests\Feature\Admin;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Roles as they were on production on 2026-12-04, run through the migration that splits the permissions. */
class SplitPermissionsMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const BEFORE = [
        'Sales' => ['catalog.view', 'customers.view', 'dashboard.view', 'leads.manage', 'orders.create', 'orders.invoice', 'orders.update-status', 'orders.view', 'payments.record', 'prices.view', 'prices.wholesale', 'production.view', 'quotes.manage'],
        'Technic' => ['bom.manage', 'catalog.view', 'dashboard.view', 'inventory.view', 'orders.update-status', 'orders.view', 'production.update', 'production.view', 'purchasing.request'],
        'Catalog' => ['blog.manage', 'catalog.edit', 'catalog.view', 'prices.view', 'prices.wholesale'],
        'Designer' => ['bom.manage', 'catalog.edit', 'catalog.view', 'inventory.view', 'prices.view'],
        'Accounting' => ['costs.manage', 'costs.view', 'expenses.manage', 'finance.view', 'inventory.manage', 'inventory.view', 'orders.view', 'prices.view', 'purchasing.request', 'purchasing.view'],
        'Admin' => ['catalog.view', 'orders.view', 'prices.view'],
    ];

    private const NEW = [
        'products.edit', 'products.delete', 'prices.edit', 'categories.manage', 'discounts.manage',
        'quotes.view', 'quotes.edit', 'quotes.discount', 'quotes.convert',
        'orders.edit', 'orders.cancel', 'orders.contact', 'designs.push-prices', 'roles.manage',
    ];

    private function migration(): object
    {
        return require base_path('database/migrations/2026_12_22_000001_split_permissions.php');
    }

    /** Put the roles back to how they were before this migration. */
    private function beforeState(): void
    {
        foreach (['catalog.edit', 'quotes.manage'] as $old) {
            Permission::firstOrCreate(['name' => $old, 'guard_name' => config('permission.defaults.guard_name', 'web')]);
        }
        foreach (self::BEFORE as $role => $permissions) {
            Role::findByName($role)->syncPermissions($permissions);
        }
        $extra = Role::firstOrCreate(['name' => 'PricedEditor', 'guard_name' => config('permission.defaults.guard_name', 'web')]);
        $extra->syncPermissions(['catalog.edit', 'costs.view']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function has(string $role): array
    {
        return Role::findByName($role)->fresh()->permissions->pluck('name')->all();
    }

    public function test_every_role_keeps_what_it_could_do()
    {
        $this->beforeState();
        $this->migration()->up();

        $sales = $this->has('Sales');
        foreach (['quotes.view', 'quotes.edit', 'quotes.discount', 'quotes.convert', 'orders.edit', 'orders.cancel', 'orders.contact', 'orders.create', 'payments.record'] as $p) {
            $this->assertContains($p, $sales, "Sales lost {$p}");
        }
        foreach (['products.edit', 'prices.edit', 'designs.push-prices', 'roles.manage', 'catalog.edit', 'quotes.manage'] as $p) {
            $this->assertNotContains($p, $sales, "Sales gained {$p}");
        }

        foreach (['Catalog', 'Designer'] as $role) {
            foreach (['products.edit', 'products.delete', 'prices.edit', 'categories.manage', 'discounts.manage'] as $p) {
                $this->assertContains($p, $this->has($role), "{$role} lost {$p}");
            }
            $this->assertNotContains('designs.push-prices', $this->has($role));
            $this->assertNotContains('catalog.edit', $this->has($role));
        }

        $technic = $this->has('Technic');
        $this->assertContains('orders.cancel', $technic);
        $this->assertContains('orders.contact', $technic);
        $this->assertNotContains('orders.edit', $technic);
        $this->assertNotContains('products.edit', $technic);

        $accounting = $this->has('Accounting');
        $this->assertContains('orders.contact', $accounting);
        $this->assertNotContains('orders.cancel', $accounting);
        $this->assertNotContains('orders.edit', $accounting);

        $this->assertContains('orders.contact', $this->has('Admin'));
        $this->assertNotContains('orders.cancel', $this->has('Admin'));
    }

    public function test_pushing_prices_goes_only_to_roles_that_had_catalogue_editing_and_costs()
    {
        $this->beforeState();
        $this->migration()->up();

        $this->assertContains('designs.push-prices', $this->has('PricedEditor'));
        foreach (array_keys(self::BEFORE) as $role) {
            $this->assertNotContains('designs.push-prices', $this->has($role), $role);
        }
    }

    public function test_no_role_gets_roles_manage_and_the_old_permissions_are_gone()
    {
        $this->beforeState();
        $this->migration()->up();

        foreach (['Sales', 'Technic', 'Catalog', 'Designer', 'Accounting', 'Admin', 'Warehouse', 'Purchasing'] as $role) {
            $this->assertNotContains('roles.manage', $this->has($role), $role);
        }
        $this->assertSame(0, Permission::whereIn('name', ['catalog.edit', 'quotes.manage'])->count());
        $this->assertSame(count(self::NEW), Permission::whereIn('name', self::NEW)->count());
    }

    public function test_it_can_run_twice()
    {
        $this->beforeState();
        $this->migration()->up();
        $once = $this->has('Sales');
        $this->migration()->up();

        $this->assertEqualsCanonicalizing($once, $this->has('Sales'));
    }

    public function test_down_gives_the_old_permissions_back()
    {
        $this->beforeState();
        $this->migration()->up();
        $this->migration()->down();

        $this->assertContains('quotes.manage', $this->has('Sales'));
        $this->assertContains('catalog.edit', $this->has('Catalog'));
        $this->assertContains('catalog.edit', $this->has('Designer'));
        $this->assertNotContains('catalog.edit', $this->has('Sales'));
        $this->assertSame(0, Permission::whereIn('name', self::NEW)->count());
    }
}
