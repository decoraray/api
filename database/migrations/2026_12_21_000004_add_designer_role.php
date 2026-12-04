<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * The product designer («طراح»): edits products and builds designs (parts, materials, adders) and sees selling
     * prices. No costs.view, so no cost, suggested price or margin anywhere; no designs.approve, so the owner approves.
     */
    protected array $grants = ['catalog.view', 'catalog.edit', 'prices.view', 'bom.manage', 'inventory.view'];

    public function up(): void
    {
        $guard = config('permission.defaults.guard_name', 'web');

        foreach ($this->grants as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => $guard]);
        }

        Role::firstOrCreate(['name' => 'Designer', 'guard_name' => $guard])->syncPermissions($this->grants);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $guard = config('permission.defaults.guard_name', 'web');

        Role::where('guard_name', $guard)->where('name', 'Designer')->get()->each->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
