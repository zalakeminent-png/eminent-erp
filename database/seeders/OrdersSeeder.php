<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use App\Support\PermissionCatalog;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Order Sheet, dispatch and raw material request permissions. Idempotent:
 * Admin gets every permission; the other core roles
 * get the recommended access once, and later matrix changes are kept.
 */
class OrdersSeeder extends Seeder
{
    public const MODULES = ['orders', 'dispatch', 'raw-material-requests'];

    public const ROLE_GRANTS_MARKER = 'orders.default-role-permissions';

    /** Grants added after the first release, each applied once on existing installs (marker => grants). */
    public const ROLE_PERMISSION_UPGRADES = [
        'orders.default-role-permissions.v2' => ['Factory Manager' => ['orders.production']],
        // Office roles see every factory's orders; factory roles only their own factory's.
        'orders.default-role-permissions.v3' => ['Accountant' => ['factories.access-all']],
    ];

    public const DEFAULT_ROLE_PERMISSIONS = [
        'Factory Manager' => ['orders.view', 'orders.production', 'dispatch.view', 'dispatch.create', 'raw-material-requests.view', 'raw-material-requests.create'],
        'Store Keeper' => ['orders.view', 'dispatch.view', 'raw-material-requests.view'],
        'Accountant' => ['orders.view', 'orders.export', 'dispatch.view', 'dispatch.export', 'raw-material-requests.view', 'factories.access-all'],
    ];

    public function run(PermissionCatalog $catalog): void
    {
        $names = collect($catalog->names())->filter(fn ($n) => in_array(explode('.', $n)[0], self::MODULES, true))->values();

        DB::transaction(function () use ($names) {
            $permissions = $names->map(fn ($n) => Permission::firstOrCreate(['name' => $n, 'guard_name' => PermissionCatalog::GUARD]));
            Role::primaryAdmin()?->givePermissionTo($permissions);

            if (! DB::table('seed_markers')->where('key', self::ROLE_GRANTS_MARKER)->exists()) {
                foreach (self::DEFAULT_ROLE_PERMISSIONS as $roleName => $granted) {
                    Role::query()->where('name', $roleName)->where('guard_name', PermissionCatalog::GUARD)->first()?->givePermissionTo($granted);
                }
                DB::table('seed_markers')->insert(['key' => self::ROLE_GRANTS_MARKER, 'applied_at' => now()]);
            }
            foreach (self::ROLE_PERMISSION_UPGRADES as $marker => $grants) {
                if (DB::table('seed_markers')->where('key', $marker)->exists()) {
                    continue;
                }
                foreach ($grants as $roleName => $granted) {
                    Role::query()->where('name', $roleName)->where('guard_name', PermissionCatalog::GUARD)->first()?->givePermissionTo($granted);
                }
                DB::table('seed_markers')->insert(['key' => $marker, 'applied_at' => now()]);
            }
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
