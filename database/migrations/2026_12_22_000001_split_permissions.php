<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Finer permissions. Each new one goes to every role that held what it replaces, so nobody gains or
     * loses an ability on deploy; the owner narrows things afterwards on the roles screen.
     */
    protected array $split = [
        'catalog.edit' => ['products.edit', 'products.delete', 'prices.edit', 'categories.manage', 'discounts.manage'],
        'quotes.manage' => ['quotes.view', 'quotes.edit', 'quotes.discount', 'quotes.convert'],
        'orders.create' => ['orders.edit'],
        'orders.update-status' => ['orders.cancel'],
        'orders.view' => ['orders.contact'],
    ];

    /** Only SuperAdmin holds these by default. */
    protected array $ownerOnly = ['designs.push-prices', 'roles.manage'];

    /** Old permissions that are deleted, and the new one that stands in for each on rollback. */
    protected array $removed = ['catalog.edit' => 'products.edit', 'quotes.manage' => 'quotes.edit'];

    public function up(): void
    {
        $guard = config('permission.defaults.guard_name', 'web');

        $created = collect($this->split)->flatten()->merge($this->ownerOnly);
        foreach ($created as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => $guard]);
        }

        foreach (Role::where('guard_name', $guard)->with('permissions')->get() as $role) {
            $has = $role->permissions->pluck('name');

            foreach ($this->split as $old => $new) {
                if ($has->contains($old)) {
                    $role->givePermissionTo($new);
                }
            }

            // Pushing suggested prices needed catalogue editing and cost access together.
            if ($has->contains('catalog.edit') && $has->contains('costs.view')) {
                $role->givePermissionTo('designs.push-prices');
            }
        }

        Permission::where('guard_name', $guard)->whereIn('name', array_keys($this->removed))->get()->each->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $guard = config('permission.defaults.guard_name', 'web');

        foreach ($this->removed as $old => $stand) {
            Permission::firstOrCreate(['name' => $old, 'guard_name' => $guard]);
        }

        foreach (Role::where('guard_name', $guard)->with('permissions')->get() as $role) {
            $has = $role->permissions->pluck('name');
            foreach ($this->removed as $old => $stand) {
                if ($has->contains($stand)) {
                    $role->givePermissionTo($old);
                }
            }
        }

        $new = collect($this->split)->flatten()->merge($this->ownerOnly);
        Permission::where('guard_name', $guard)->whereIn('name', $new)->get()->each->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
