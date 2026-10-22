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

    /** Grants added after the first release, applied once on existing installs. */
    public const ROLE_GRANTS_V2_MARKER = 'orders.default-role-permissions.v2';

    public const ROLE_PERMISSIONS_V2 = ['Factory Manager' => ['orders.production']];

    public const DEFAULT_ROLE_PERMISSIONS = [
        'Factory Manager' => ['orders.view', 'orders.production', 'dispatch.view', 'dispatch.create', 'raw-material-requests.view', 'raw-material-requests.create'],
        'Store Keeper' => ['orders.view', 'dispatch.view', 'raw-material-requests.view'],
        'Accountant' => ['orders.view', 'orders.export', 'dispatch.view', 'dispatch.export', 'raw-material-requests.view'],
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
            if (! DB::table('seed_markers')->where('key', self::ROLE_GRANTS_V2_MARKER)->exists()) {
                foreach (self::ROLE_PERMISSIONS_V2 as $roleName => $granted) {
                    Role::query()->where('name', $roleName)->where('guard_name', PermissionCatalog::GUARD)->first()?->givePermissionTo($granted);
                }
                DB::table('seed_markers')->insert(['key' => self::ROLE_GRANTS_V2_MARKER, 'applied_at' => now()]);
            }
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
