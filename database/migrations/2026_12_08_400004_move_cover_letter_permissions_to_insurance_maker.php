<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Owner decision on already-seeded databases: registration via the cover letter (Manual Book 4.5) moves from Staf
 * Bisnis to Staf Asuransi.
 */
return new class extends Migration
{
    private const PERMISSIONS = ['Create:InsuranceCoverLetter', 'Generate:InsuranceCoverLetter'];

    public function up(): void
    {
        $this->move(from: 'business_maker', to: 'insurance_maker');
    }

    public function down(): void
    {
        $this->move(from: 'insurance_maker', to: 'business_maker');
    }

    private function move(string $from, string $to): void
    {
        $guard = config('auth.defaults.guard', 'web');

        // A fresh database gets the roles from RolePermissionSeeder.
        if (! Role::query()->where('guard_name', $guard)->exists()) {
            return;
        }

        $permissions = array_map(fn (string $name): Permission => Permission::findOrCreate($name, $guard), self::PERMISSIONS);

        Role::query()->where('name', $from)->where('guard_name', $guard)->first()?->revokePermissionTo($permissions);
        Role::findOrCreate($to, $guard)->givePermissionTo($permissions);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
