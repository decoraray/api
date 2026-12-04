<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /** What Accounting is given besides the new expenses.manage: warehouse entry and raising purchase requests. */
    private array $extraGrants = ['inventory.manage', 'purchasing.request'];

    public function up(): void
    {
        $guard = config('permission.defaults.guard_name', 'web');

        Permission::firstOrCreate(['name' => 'expenses.manage', 'guard_name' => $guard]);
        foreach ($this->extraGrants as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => $guard]);
        }

        Role::firstOrCreate(['name' => 'Accounting', 'guard_name' => $guard])
            ->givePermissionTo(['expenses.manage', ...$this->extraGrants]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $guard = config('permission.defaults.guard_name', 'web');

        // The other two permissions exist without this migration; only Accounting loses them.
        Role::where('guard_name', $guard)->where('name', 'Accounting')->first()?->revokePermissionTo($this->extraGrants);
        Permission::where('guard_name', $guard)->where('name', 'expenses.manage')->get()->each->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
