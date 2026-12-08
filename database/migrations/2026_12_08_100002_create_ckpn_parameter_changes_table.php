<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ckpn_parameter_changes', function (Blueprint $table) {
            $table->id();
            $table->string('subject_type');
            $table->unsignedBigInteger('subject_id');
            $table->string('field');
            $table->string('old_value')->nullable();
            $table->string('new_value')->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('changed_at');

            $table->index(['subject_type', 'subject_id', 'field', 'changed_at'], 'ckpn_param_changes_lookup_idx');
        });

        // Already-seeded databases get the view permissions without re-running RolePermissionSeeder.
        $guard = config('auth.defaults.guard', 'web');
        $permissions = collect(['ViewAny:CkpnParameterChange', 'View:CkpnParameterChange'])
            ->map(fn (string $name): Permission => Permission::findOrCreate($name, $guard));

        Role::query()
            ->where('guard_name', $guard)
            ->whereIn('name', ['super_admin', 'accounting_maker', 'accounting_approver', 'auditor'])
            ->get()
            ->each(fn (Role $role) => $role->givePermissionTo($permissions));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::query()
            ->whereIn('name', ['ViewAny:CkpnParameterChange', 'View:CkpnParameterChange'])
            ->where('guard_name', config('auth.defaults.guard', 'web'))
            ->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Schema::dropIfExists('ckpn_parameter_changes');
    }
};
