<?php

namespace Tests\Feature\Admin;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/** config/permissions.php is the one list: it must match the database and what the routes ask for. */
class PermissionCatalogueTest extends TestCase
{
    use RefreshDatabase;

    private function catalogue(): array
    {
        return Arr::flatten(array_map(fn ($g) => array_keys($g['permissions']), config('permissions.groups')));
    }

    public function test_the_database_permissions_are_exactly_the_catalogue()
    {
        $this->assertEqualsCanonicalizing($this->catalogue(), Permission::pluck('name')->all());
    }

    public function test_no_permission_is_listed_twice()
    {
        $this->assertSame(array_values(array_unique($this->catalogue())), $this->catalogue());
    }

    public function test_every_route_permission_is_in_the_catalogue()
    {
        $used = collect(Route::getRoutes())
            ->filter(fn ($r) => Str::startsWith($r->uri(), 'api/v1/admin/'))
            ->flatMap(fn ($r) => $r->gatherMiddleware())
            ->filter(fn ($m) => is_string($m) && Str::startsWith($m, 'permission:'))
            ->flatMap(fn ($m) => explode('|', Str::after($m, 'permission:')))
            ->unique()
            ->values();

        $this->assertNotEmpty($used);
        $this->assertSame([], $used->diff($this->catalogue())->values()->all(), 'Route permissions missing from config/permissions.php');
    }

    public function test_every_group_and_permission_has_a_persian_label_and_the_sensitive_ones_are_marked()
    {
        foreach (config('permissions.groups') as $key => $group) {
            $this->assertNotEmpty($group['label'], $key);
            foreach ($group['permissions'] as $name => $p) {
                $this->assertMatchesRegularExpression('/\p{Arabic}/u', $p['label'], $name);
            }
        }

        $flat = Arr::collapse(array_map(fn ($g) => $g['permissions'], config('permissions.groups')));
        foreach (['costs.view', 'finance.view', 'prices.wholesale', 'staff.manage', 'roles.manage'] as $name) {
            $this->assertTrue($flat[$name]['sensitive'] ?? false, $name);
        }
        $this->assertFalse($flat['products.edit']['sensitive'] ?? false);
    }

    public function test_every_staff_role_has_a_label()
    {
        foreach (\App\Models\User::STAFF_ROLES as $role) {
            $this->assertArrayHasKey($role, config('permissions.roles'));
        }
    }
}
