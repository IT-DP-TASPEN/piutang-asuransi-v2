<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Manual Book approval chain on already-seeded databases: it_user becomes it_maker in place (user assignments stay),
 * insurance_maker and it_approver are created, and the verifier roles get the permissions to act on their steps.
 */
return new class extends Migration
{
    private const GRANTS = [
        'it_maker' => ['ConfirmCollectabilityChange:InsuranceReceivable'],
        'it_approver' => ['ApproveApproval:InsuranceReceivable', 'ReturnApproval:InsuranceReceivable'],
        'insurance_maker' => ['ApproveApproval:InsuranceReceivable', 'ReturnApproval:InsuranceReceivable'],
        'business_maker' => ['ApproveApproval:InsuranceReceivable', 'ReturnApproval:InsuranceReceivable'],
        'accounting_maker' => ['ApproveApproval:InsuranceReceivable', 'ReturnApproval:InsuranceReceivable'],
    ];

    private const CENTRAL_VIEW_PERMISSIONS = [
        'ViewAny:InsuranceReceivable', 'View:InsuranceReceivable',
        'ViewAny:InsuranceReceivableDocument', 'View:InsuranceReceivableDocument',
        'ViewAny:ApprovalRequest', 'View:ApprovalRequest',
        'ViewAny:ApprovalStep', 'View:ApprovalStep',
        'ViewAny:ApprovalLog', 'View:ApprovalLog',
        'ViewAny:InsuranceReceivableFieldChangeLog', 'View:InsuranceReceivableFieldChangeLog',
        'ViewAny:InsuranceReceivableInstallmentRepayment', 'View:InsuranceReceivableInstallmentRepayment',
        'ViewAny:ReceivablePayment', 'View:ReceivablePayment',
        'ViewAny:ReceivablePaymentRequest', 'View:ReceivablePaymentRequest',
        'ViewAny:EarlyTerminationTransaction', 'View:EarlyTerminationTransaction',
        'ViewAny:ClaimStatusChangeRequest', 'View:ClaimStatusChangeRequest',
        'ViewAny:InsuranceCoverLetter', 'View:InsuranceCoverLetter',
        'ViewAny:CkpnWorkpaper', 'View:CkpnWorkpaper',
        'ViewAny:CkpnWorkpaperItem', 'View:CkpnWorkpaperItem',
        'ViewAny:CkpnAdjustment', 'View:CkpnAdjustment',
        'ViewAny:ApiIntegrationLog', 'View:ApiIntegrationLog',
    ];

    public function up(): void
    {
        $guard = config('auth.defaults.guard', 'web');

        // A fresh database gets the roles from RolePermissionSeeder.
        if (! Role::query()->where('guard_name', $guard)->exists()) {
            return;
        }

        Role::query()->where('name', 'it_user')->where('guard_name', $guard)->update(['name' => 'it_maker']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (['it_maker', 'it_approver', 'insurance_maker'] as $name) {
            Role::findOrCreate($name, $guard)->givePermissionTo($this->permissions(self::CENTRAL_VIEW_PERMISSIONS, $guard));
        }

        foreach (self::GRANTS as $roleName => $permissions) {
            Role::query()->where('name', $roleName)->where('guard_name', $guard)->first()
                ?->givePermissionTo($this->permissions($permissions, $guard));
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $guard = config('auth.defaults.guard', 'web');

        foreach (['business_maker', 'accounting_maker'] as $roleName) {
            Role::query()->where('name', $roleName)->where('guard_name', $guard)->first()
                ?->revokePermissionTo(['ApproveApproval:InsuranceReceivable', 'ReturnApproval:InsuranceReceivable']);
        }

        Role::query()->whereIn('name', ['it_approver', 'insurance_maker'])->where('guard_name', $guard)->delete();
        Role::query()->where('name', 'it_maker')->where('guard_name', $guard)->update(['name' => 'it_user']);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * @param  list<string>  $names
     * @return list<Permission>
     */
    private function permissions(array $names, string $guard): array
    {
        return array_map(fn (string $name): Permission => Permission::findOrCreate($name, $guard), $names);
    }
};
