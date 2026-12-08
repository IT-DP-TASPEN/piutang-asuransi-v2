<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RolePermissionSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public const DELETE_ACTIONS = ['Delete', 'DeleteAny', 'Restore', 'RestoreAny', 'ForceDelete', 'ForceDeleteAny'];

    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $guardName = config('auth.defaults.guard', 'web');
        $actions = [
            'ViewAny',
            'View',
            'Create',
            'Update',
            'Delete',
            'DeleteAny',
            'Restore',
            'ForceDelete',
            'ForceDeleteAny',
            'RestoreAny',
            'Replicate',
            'Reorder',
        ];
        $subjects = [
            'BranchOffice',
            'InsuranceCompany',
            'ClaimDocumentType',
            'ClaimDocumentRequirement',
            'InsuranceCoverLetterSetting',
            'ClaimStatus',
            'CkpnAgeBucket',
            'CkpnCalculationRule',
            'CkpnParameterChange',
            'ApprovalRequest',
            'ApprovalStep',
            'ApprovalLog',
            'InsuranceReceivable',
            'InsuranceReceivableDocument',
            'InsuranceReceivableFieldChangeLog',
            'InsuranceReceivableInstallmentRepayment',
            'ReceivablePayment',
            'ReceivablePaymentRequest',
            'EarlyTerminationTransaction',
            'ClaimStatusChangeRequest',
            'InsuranceCoverLetter',
            'CkpnWorkpaper',
            'CkpnWorkpaperItem',
            'CkpnAdjustment',
            'GlToGlTransaction',
            'ApiIntegrationLog',
            'Role',
            'User',
        ];

        $permissions = collect($subjects)
            ->flatMap(function (string $subject) use ($actions): array {
                $subjectActions = match ($subject) {
                    'ReceivablePayment' => ['ViewAny', 'View', 'Create'],
                    // Written by the observer only.
                    'CkpnParameterChange' => ['ViewAny', 'View'],
                    // Closed through Cancel only, so the audit trail stays (#12).
                    'InsuranceReceivable', 'ClaimStatusChangeRequest' => array_values(array_diff($actions, self::DELETE_ACTIONS)),
                    default => $actions,
                };

                return array_map(
                    fn (string $action): string => "{$action}:{$subject}",
                    $subjectActions,
                );
            })
            ->merge([
                'RunInquiry:InsuranceReceivable',
                'ApproveApproval:InsuranceReceivable',
                'RejectApproval:InsuranceReceivable',
                'ReturnApproval:InsuranceReceivable',
                'ViewAllPending:ApprovalRequest',
                'ConfirmCollectabilityChange:InsuranceReceivable',
                'RetryInstallmentRepayment:InsuranceReceivable',
                'ResolveInstallmentRepayment:InsuranceReceivable',
                'SubmitManualEarlyTerminationConfirmation:InsuranceReceivable',
                'ExecuteEarlyTermination:InsuranceReceivable',
                'Cancel:InsuranceReceivable',
                'ResolveEarlyTermination:InsuranceReceivable',
                'ReconcileEarlyTerminationTopUp:InsuranceReceivable',
                'CloseAccountingFollowUp:InsuranceReceivable',
                'Submit:ClaimStatusChangeRequest',
                'Approve:ClaimStatusChangeRequest',
                'Reject:ClaimStatusChangeRequest',
                'Return:ClaimStatusChangeRequest',
                'Cancel:ClaimStatusChangeRequest',
                'Submit:ReceivablePaymentRequest',
                'Approve:ReceivablePaymentRequest',
                'Reject:ReceivablePaymentRequest',
                'Retry:ReceivablePaymentRequest',
                'Resolve:ReceivablePaymentRequest',
                'Generate:InsuranceCoverLetter',
                'Generate:CkpnWorkpaper',
                'Recalculate:CkpnWorkpaper',
                'Submit:CkpnWorkpaper',
                'Approve:CkpnWorkpaper',
                'Reject:CkpnWorkpaper',
                'Return:CkpnWorkpaper',
                'Submit:CkpnAdjustment',
                'Approve:CkpnAdjustment',
                'Reject:CkpnAdjustment',
                'Return:CkpnAdjustment',
                'Cancel:CkpnAdjustment',
                'GenerateExport:CkpnWorkpaper',
            ]);

        $permissions->each(fn (string $permission): Permission => Permission::query()->firstOrCreate([
            'name' => $permission,
            'guard_name' => $guardName,
        ]));

        $roles = collect([
            'super_admin',
            'branch_maker',
            'branch_approver',
            'it_maker',
            'it_approver',
            'accounting_maker',
            'accounting_approver',
            'insurance_maker',
            'insurance_approver',
            'business_maker',
            'business_approver',
            'auditor',
        ])->mapWithKeys(fn (string $role): array => [
            $role => Role::query()->firstOrCreate(['name' => $role, 'guard_name' => $guardName]),
        ]);

        $roles->get('super_admin')->syncPermissions(
            Permission::query()
                ->where('guard_name', $guardName)
                ->pluck('name')
                ->all(),
        );

        /** @var Collection<int, string> $viewPermissions */
        $viewPermissions = $permissions->filter(
            fn (string $permission): bool => str_starts_with($permission, 'ViewAny:')
                || str_starts_with($permission, 'View:'),
        );

        $roles->get('auditor')->syncPermissions([
            ...$viewPermissions->values()->all(),
            'ViewAllPending:ApprovalRequest',
        ]);

        $centralViewPermissions = [
            'ViewAny:InsuranceReceivable',
            'View:InsuranceReceivable',
            'ViewAny:InsuranceReceivableDocument',
            'View:InsuranceReceivableDocument',
            'ViewAny:ApprovalRequest',
            'View:ApprovalRequest',
            'ViewAny:ApprovalStep',
            'View:ApprovalStep',
            'ViewAny:ApprovalLog',
            'View:ApprovalLog',
            'ViewAny:InsuranceReceivableFieldChangeLog',
            'View:InsuranceReceivableFieldChangeLog',
            'ViewAny:InsuranceReceivableInstallmentRepayment',
            'View:InsuranceReceivableInstallmentRepayment',
            'ViewAny:ReceivablePayment',
            'View:ReceivablePayment',
            'ViewAny:ReceivablePaymentRequest',
            'View:ReceivablePaymentRequest',
            'ViewAny:EarlyTerminationTransaction',
            'View:EarlyTerminationTransaction',
            'ViewAny:ClaimStatusChangeRequest',
            'View:ClaimStatusChangeRequest',
            'ViewAny:InsuranceCoverLetter',
            'View:InsuranceCoverLetter',
            'ViewAny:CkpnWorkpaper',
            'View:CkpnWorkpaper',
            'ViewAny:CkpnWorkpaperItem',
            'View:CkpnWorkpaperItem',
            'ViewAny:CkpnAdjustment',
            'View:CkpnAdjustment',
            'ViewAny:ApiIntegrationLog',
            'View:ApiIntegrationLog',
        ];

        // Staf IT verifies through Confirm Collectability; Asmen/Manajer IT approves or returns it to Staf IT.
        $roles->get('it_maker')->syncPermissions([
            ...$centralViewPermissions,
            'ConfirmCollectabilityChange:InsuranceReceivable',
        ]);

        $roles->get('it_approver')->syncPermissions([
            ...$centralViewPermissions,
            'ApproveApproval:InsuranceReceivable',
            'ReturnApproval:InsuranceReceivable',
        ]);

        $roles->get('accounting_maker')->syncPermissions([
            ...$centralViewPermissions,
            'ApproveApproval:InsuranceReceivable',
            'ReturnApproval:InsuranceReceivable',
            'SubmitManualEarlyTerminationConfirmation:InsuranceReceivable',
            'Create:ReceivablePaymentRequest',
            'Submit:ReceivablePaymentRequest',
            'Create:CkpnWorkpaper',
            'Update:CkpnWorkpaper',
            'Generate:CkpnWorkpaper',
            'Recalculate:CkpnWorkpaper',
            'Submit:CkpnWorkpaper',
            'GenerateExport:CkpnWorkpaper',
            'Create:CkpnAdjustment',
            'Update:CkpnAdjustment',
            'Submit:CkpnAdjustment',
            'Cancel:CkpnAdjustment',
        ]);

        $roles->get('accounting_approver')->syncPermissions([
            ...$centralViewPermissions,
            'ApproveApproval:InsuranceReceivable',
            'RejectApproval:InsuranceReceivable',
            'ReturnApproval:InsuranceReceivable',
            'RetryInstallmentRepayment:InsuranceReceivable',
            'ResolveInstallmentRepayment:InsuranceReceivable',
            'ExecuteEarlyTermination:InsuranceReceivable',
            'ResolveEarlyTermination:InsuranceReceivable',
            'ReconcileEarlyTerminationTopUp:InsuranceReceivable',
            'CloseAccountingFollowUp:InsuranceReceivable',
            'Create:EarlyTerminationTransaction',
            'Update:EarlyTerminationTransaction',
            'Approve:ReceivablePaymentRequest',
            'Reject:ReceivablePaymentRequest',
            'Retry:ReceivablePaymentRequest',
            'Resolve:ReceivablePaymentRequest',
        ]);

        $roles->get('business_maker')->syncPermissions([
            ...$centralViewPermissions,
            'ApproveApproval:InsuranceReceivable',
            'ReturnApproval:InsuranceReceivable',
        ]);

        $roles->get('business_approver')->syncPermissions([
            ...$centralViewPermissions,
            'ApproveApproval:InsuranceReceivable',
            'RejectApproval:InsuranceReceivable',
            'ReturnApproval:InsuranceReceivable',
        ]);

        // Registration via the cover letter (Manual Book 4.5) and insurer decisions (4.6-4.8): Staf Asuransi records,
        // Manajer Asuransi approves.
        $roles->get('insurance_maker')->syncPermissions([
            ...$centralViewPermissions,
            'ApproveApproval:InsuranceReceivable',
            'ReturnApproval:InsuranceReceivable',
            'Create:ClaimStatusChangeRequest',
            'Update:ClaimStatusChangeRequest',
            'Submit:ClaimStatusChangeRequest',
            'Cancel:ClaimStatusChangeRequest',
            'Create:InsuranceCoverLetter',
            'Generate:InsuranceCoverLetter',
        ]);

        $roles->get('insurance_approver')->syncPermissions([
            ...$centralViewPermissions,
            'ApproveApproval:InsuranceReceivable',
            'RejectApproval:InsuranceReceivable',
            'ReturnApproval:InsuranceReceivable',
            'Approve:ClaimStatusChangeRequest',
            'Reject:ClaimStatusChangeRequest',
            'Return:ClaimStatusChangeRequest',
        ]);

        $roles->get('accounting_maker')->givePermissionTo(['ViewAny:GlToGlTransaction', 'View:GlToGlTransaction', 'ViewAny:CkpnParameterChange', 'View:CkpnParameterChange']);

        $roles->get('accounting_approver')->givePermissionTo([
            'ViewAny:GlToGlTransaction',
            'View:GlToGlTransaction',
            'ViewAny:CkpnParameterChange',
            'View:CkpnParameterChange',
            'Approve:CkpnWorkpaper',
            'Reject:CkpnWorkpaper',
            'Return:CkpnWorkpaper',
            'Approve:CkpnAdjustment',
            'Reject:CkpnAdjustment',
            'Return:CkpnAdjustment',
        ]);

        $roles->get('branch_maker')->syncPermissions([
            'ViewAny:InsuranceReceivable',
            'View:InsuranceReceivable',
            'Create:InsuranceReceivable',
            'Update:InsuranceReceivable',
            'RunInquiry:InsuranceReceivable',
            'Cancel:InsuranceReceivable',
            'ViewAny:InsuranceReceivableDocument',
            'View:InsuranceReceivableDocument',
            'ViewAny:ClaimStatusChangeRequest',
            'View:ClaimStatusChangeRequest',
            'ViewAny:ReceivablePayment',
            'View:ReceivablePayment',
            'ViewAny:ReceivablePaymentRequest',
            'View:ReceivablePaymentRequest',
            'ViewAny:InsuranceCoverLetter',
            'View:InsuranceCoverLetter',
            'ViewAny:CkpnWorkpaper',
            'View:CkpnWorkpaper',
            'ViewAny:CkpnWorkpaperItem',
            'View:CkpnWorkpaperItem',
            'ViewAny:CkpnAdjustment',
            'View:CkpnAdjustment',
            'Create:InsuranceReceivableDocument',
            'Update:InsuranceReceivableDocument',
            'Delete:InsuranceReceivableDocument',
            'DeleteAny:InsuranceReceivableDocument',
        ]);

        $roles->get('branch_approver')->syncPermissions([
            'ViewAny:InsuranceReceivable',
            'View:InsuranceReceivable',
            'ApproveApproval:InsuranceReceivable',
            'RejectApproval:InsuranceReceivable',
            'ReturnApproval:InsuranceReceivable',
            'ViewAny:InsuranceReceivableDocument',
            'View:InsuranceReceivableDocument',
            'ViewAny:ClaimStatusChangeRequest',
            'View:ClaimStatusChangeRequest',
            'ViewAny:ReceivablePayment',
            'View:ReceivablePayment',
            'ViewAny:ReceivablePaymentRequest',
            'View:ReceivablePaymentRequest',
            'ViewAny:InsuranceCoverLetter',
            'View:InsuranceCoverLetter',
            'ViewAny:CkpnWorkpaper',
            'View:CkpnWorkpaper',
            'ViewAny:CkpnWorkpaperItem',
            'View:CkpnWorkpaperItem',
            'ViewAny:CkpnAdjustment',
            'View:CkpnAdjustment',
            'ViewAny:ApprovalRequest',
            'View:ApprovalRequest',
            'ViewAny:ApprovalStep',
            'View:ApprovalStep',
            'ViewAny:ApprovalLog',
            'View:ApprovalLog',
        ]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
