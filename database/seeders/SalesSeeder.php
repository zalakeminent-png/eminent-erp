<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use App\Support\PermissionCatalog;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Sales master permissions (selling companies, customers, customer
 * documents). Idempotent: Admin gets every permission; the other core roles
 * get the recommended access once, and later matrix changes are kept.
 */
class SalesSeeder extends Seeder
{
    public const MODULES = ['sales-companies', 'customers', 'customer-documents'];

    public const ROLE_GRANTS_MARKER = 'sales.default-role-permissions';

    public const DEFAULT_ROLE_PERMISSIONS = [
        'Factory Manager' => ['sales-companies.view'],
        'Accountant' => ['sales-companies.view', 'customers.view', 'customers.export', 'customer-documents.view'],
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
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
