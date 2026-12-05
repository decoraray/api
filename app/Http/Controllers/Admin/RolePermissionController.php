<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The owner's roles-and-permissions matrix. SuperAdmin is shown with everything and cannot be changed:
 * it passes every check through Gate::before rather than through permission rows.
 */
class RolePermissionController extends Controller
{
    public function index()
    {
        $catalogue = $this->catalogue();
        $labels = config('permissions.roles');

        $held = Role::with('permissions')->whereIn('name', User::STAFF_ROLES)->get()->keyBy('name');

        $roles = collect(User::STAFF_ROLES)->map(function (string $name) use ($held, $catalogue, $labels) {
            $locked = $name === 'SuperAdmin';

            return [
                'name' => $name,
                'label' => $labels[$name] ?? $name,
                'locked' => $locked,
                'permissions' => $locked
                    ? $catalogue
                    : $this->inCatalogue($held[$name]?->permissions->pluck('name')->all() ?? [], $catalogue),
            ];
        })->values();

        $groups = collect(config('permissions.groups'))->map(fn (array $group, string $key) => [
            'key' => $key,
            'label' => $group['label'],
            'permissions' => collect($group['permissions'])->map(fn (array $p, string $name) => [
                'name' => $name,
                'label' => $p['label'],
                'sensitive' => (bool) ($p['sensitive'] ?? false),
            ])->values(),
        ])->values();

        return response()->json(['groups' => $groups, 'roles' => $roles]);
    }

    public function update(Request $request, string $role)
    {
        abort_unless(in_array($role, User::STAFF_ROLES, true), 404);

        if ($role === 'SuperAdmin') {
            return response()->json(['message' => 'SuperAdmin always has every permission and cannot be changed.'], 422);
        }

        $catalogue = $this->catalogue();
        $data = $request->validate([
            'permissions' => ['present', 'array'],
            'permissions.*' => ['string', 'distinct', Rule::in($catalogue)],
        ]);

        $model = Role::where('name', $role)->firstOrFail();
        $old = $this->inCatalogue($model->permissions()->pluck('name')->all(), $catalogue);
        $new = $this->inCatalogue($data['permissions'], $catalogue);

        $added = array_values(array_diff($new, $old));
        $removed = array_values(array_diff($old, $new));

        if ($added || $removed) {
            $model->syncPermissions($new);
            app(PermissionRegistrar::class)->forgetCachedPermissions();

            activity('roles')
                ->event('permissions_changed')
                ->performedOn($model)
                ->causedBy($request->user())
                ->withProperties([
                    'old' => ['permissions' => $old],
                    'attributes' => ['permissions' => $new],
                    'added' => $added,
                    'removed' => $removed,
                ])
                ->log('Permissions changed');
        }

        return response()->json(['name' => $role, 'permissions' => $new, 'added' => $added, 'removed' => $removed]);
    }

    /** Every permission name in the catalogue, in catalogue order. */
    private function catalogue(): array
    {
        return array_values(Arr::flatten(array_map(
            fn (array $group) => array_keys($group['permissions']),
            config('permissions.groups')
        )));
    }

    /** A role's permissions in catalogue order (anything the catalogue does not list is left out). */
    private function inCatalogue(array $names, array $catalogue): array
    {
        return array_values(array_intersect($catalogue, $names));
    }
}
