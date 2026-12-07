<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Already-seeded databases get the new permission without re-running RolePermissionSeeder.
 */
return new class extends Migration
{
    public function up(): void
    {
        $permission = Permission::findOrCreate('CloseAccountingFollowUp:InsuranceReceivable', config('auth.defaults.guard', 'web'));

        Role::query()
            ->where('guard_name', config('auth.defaults.guard', 'web'))
            ->whereIn('name', ['super_admin', 'accounting_approver'])
            ->get()
            ->each(fn (Role $role) => $role->givePermissionTo($permission));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::query()->where('name', 'CloseAccountingFollowUp:InsuranceReceivable')->where('guard_name', config('auth.defaults.guard', 'web'))->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
