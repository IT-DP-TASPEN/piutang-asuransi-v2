<?php

namespace App\Services\Approval;

use App\Actions\CkpnAdjustment\ApplyApprovedCkpnAdjustmentAction;
use App\Actions\ClaimFollowUp\ClaimFollowUpAction;
use App\Actions\InsuranceReceivable\QueueEarlyTerminationAction;
use App\Jobs\RunKolekRpaJob;
use App\Models\ApprovalRequest;
use App\Models\CkpnAdjustment;
use App\Models\ClaimFollowUp;
use App\Models\ClaimStatus;
use App\Models\ClaimStatusChangeRequest;
use App\Models\InsuranceReceivable;
use App\Models\User;
use App\Services\InsuranceReceivable\InsuranceReceivableStageLogger;
use App\Services\InsuranceReceivable\OperRepaymentAccount;
use App\Services\InsuranceReceivable\ResolveClaimDocumentChecklist;
use App\Services\Notification\BranchClaimNotifier;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ApprovalFinalizationService
{
    public function __construct(
        private readonly InsuranceReceivableStageLogger $stageLogger,
        private readonly ApplyApprovedCkpnAdjustmentAction $applyApprovedCkpnAdjustmentAction,
        private readonly QueueEarlyTerminationAction $queueEarlyTerminationAction,
        private readonly OperRepaymentAccount $operAccount,
        private readonly BranchClaimNotifier $branchNotifier,
    ) {}

    public function finalize(ApprovalRequest $approvalRequest, User $actor, ?string $notes = null): void
    {
        match ($approvalRequest->workflow_code) {
            ApprovalRequest::WORKFLOW_CLAIM_SUBMISSION_BRANCH => $this->finalizeBranchSubmission($approvalRequest, $actor, $notes),
            ApprovalRequest::WORKFLOW_IT_RECEIVABLE_FORMATION => $this->finalizeItFormation($approvalRequest, $actor, $notes),
            ApprovalRequest::WORKFLOW_ACCOUNTING_RECEIVABLE_VALIDATION => $this->finalizeAccountingValidation($approvalRequest, $actor, $notes),
            ApprovalRequest::WORKFLOW_CLAIM_STATUS_UPDATE => $this->finalizeClaimStatusUpdate($approvalRequest, $actor, $notes),
            ApprovalRequest::WORKFLOW_CKPN_ADJUSTMENT => $this->finalizeCkpnAdjustment($approvalRequest, $actor),
            ApprovalRequest::WORKFLOW_DOCUMENT_COMPLETENESS => $this->finalizeDocumentCompleteness($approvalRequest, $actor, $notes),
            ApprovalRequest::WORKFLOW_CLAIM_FOLLOW_UP => $this->finalizeClaimFollowUp($approvalRequest, $actor, $notes),
            default => null,
        };
    }

    private function finalizeBranchSubmission(ApprovalRequest $approvalRequest, User $actor, ?string $notes): void
    {
        $receivable = $approvalRequest->approvable;

        if (! $receivable instanceof InsuranceReceivable) {
            return;
        }

        $fromStatus = $receivable->workflow_status;
        $rpaEnabled = (bool) config('services.fincloud_web.collectability_rpa_enabled', true);

        $receivable->forceFill([
            'workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_COLLECTABILITY_CONFIRMATION_PENDING,
            'approved_at' => now(),
        ])->save();

        $this->stageLogger->log(
            receivable: $receivable,
            event: 'initial_approval_chain_completed',
            fromStatus: $fromStatus,
            toStatus: InsuranceReceivable::WORKFLOW_STATUS_COLLECTABILITY_CONFIRMATION_PENDING,
            description: $rpaEnabled
                ? 'Initial formation approval chain completed. Collectability RPA queued; awaiting IT confirmation of collectability 5 and branch OPER repayment account.'
                : 'Initial formation approval chain completed. Collectability RPA disabled; change collectability to 5 manually in Fincloud, then await IT confirmation of collectability 5 and branch OPER repayment account.',
            actor: $actor,
            approvalRequest: $approvalRequest,
        );

        // Resolved here, not injected: ApprovalService already depends on this service.
        app(ApprovalService::class)->submit(
            approvable: $receivable,
            workflowCode: ApprovalRequest::WORKFLOW_IT_RECEIVABLE_FORMATION,
            actor: $actor,
            notes: 'Initial approval chain completed. Awaiting IT verification of collectability 5 and branch OPER repayment account.',
        );

        if ($rpaEnabled) {
            RunKolekRpaJob::dispatch($receivable->id, RunKolekRpaJob::OPERATION_COLLECTABILITY)->afterCommit();
        }
    }

    private function finalizeItFormation(ApprovalRequest $approvalRequest, User $actor, ?string $notes): void
    {
        $receivable = $approvalRequest->approvable;

        if (! $receivable instanceof InsuranceReceivable) {
            return;
        }

        $accountingRequest = app(ApprovalService::class)->submit(
            approvable: $receivable,
            workflowCode: ApprovalRequest::WORKFLOW_ACCOUNTING_RECEIVABLE_VALIDATION,
            actor: $actor,
            notes: $notes ?: 'IT approved collectability 5 and branch OPER repayment account.',
        );

        $fromStatus = $receivable->workflow_status;
        $receivable->forceFill([
            'workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_ACCOUNTING_VALIDATION,
            'last_error_message' => null,
        ])->save();

        $this->stageLogger->log(
            receivable: $receivable,
            event: 'it_formation_approved',
            fromStatus: $fromStatus,
            toStatus: InsuranceReceivable::WORKFLOW_STATUS_ACCOUNTING_VALIDATION,
            description: $notes ?: 'IT approved collectability 5 and branch OPER repayment account. Accounting validation requested.',
            actor: $actor,
            approvalRequest: $accountingRequest,
        );
    }

    private function finalizeAccountingValidation(ApprovalRequest $approvalRequest, User $actor, ?string $notes): void
    {
        $receivable = $approvalRequest->approvable;

        if (! $receivable instanceof InsuranceReceivable) {
            return;
        }

        $fromStatus = $receivable->workflow_status;

        DB::transaction(function () use ($receivable, $actor, $approvalRequest, $fromStatus, $notes): void {
            $locked = InsuranceReceivable::query()
                ->whereKey($receivable->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $this->operAccount->assertMatches($locked);

            if (trim((string) $locked->collectability) !== '5') {
                throw ValidationException::withMessages([
                    'collectability' => 'Fresh collectability must remain 5 for receivable formation; actual: '.($locked->collectability ?: '(empty)').'.',
                ]);
            }

            $amount = $this->finalReceivableAmount($locked);

            $locked->forceFill([
                'receivable_formation_date' => now()->toDateString(),
                'receivable_amount' => $amount,
                'remaining_receivable_amount' => $amount,
                'workflow_status' => InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED,
                'system_status' => InsuranceReceivable::SYSTEM_STATUS_EARLY_TERMINATION_PENDING,
                'last_error_message' => null,
                'approved_at' => now(),
            ])->save();

            $this->stageLogger->log(
                receivable: $locked,
                event: 'accounting_validation_approved',
                fromStatus: $fromStatus,
                toStatus: InsuranceReceivable::WORKFLOW_STATUS_RECEIVABLE_FORMED,
                description: $notes ?: 'Accounting validation approved.',
                metadata: ['receivable_amount' => $amount],
                actor: $actor,
                approvalRequest: $approvalRequest,
            );

        });

        $this->queueEarlyTerminationAction->handle($receivable->refresh(), $actor);
    }

    private function finalReceivableAmount(InsuranceReceivable $receivable): string
    {
        $contract = $this->normalizedMoney($receivable->contract_outstanding_amount, 'Contract outstanding is required to form receivable.');
        $fincloud = $this->normalizedMoney($receivable->loan_outstanding, 'Fresh Fincloud outstanding is required to form receivable.');

        if (BigDecimal::of($contract)->isLessThanOrEqualTo('0')) {
            throw ValidationException::withMessages([
                'contract_outstanding' => 'Contract Outstanding must be greater than zero.',
            ]);
        }

        if (BigDecimal::of($contract)->isGreaterThan(BigDecimal::of($fincloud))) {
            throw ValidationException::withMessages([
                'contract_outstanding' => 'Contract Outstanding cannot exceed fresh Fincloud outstanding.',
            ]);
        }

        return $contract;
    }

    private function normalizedMoney(mixed $amount, string $message): string
    {
        if ($amount === null || $amount === '') {
            throw ValidationException::withMessages([
                'loan_outstanding' => $message,
            ]);
        }

        return (string) BigDecimal::of(str_replace(',', '', (string) $amount))->toScale(2, RoundingMode::HalfUp);
    }

    private function finalizeClaimStatusUpdate(ApprovalRequest $approvalRequest, User $actor, ?string $notes): void
    {
        $request = $approvalRequest->approvable;

        if (! $request instanceof ClaimStatusChangeRequest) {
            return;
        }

        // Requests submitted before the decision date existed must not slip through incomplete.
        ClaimStatusChangeRequest::assertValidDecision($request->to_claim_status_id, $request->decision_date, $request->reason);

        $receivable = InsuranceReceivable::query()->whereKey($request->insurance_receivable_id)->lockForUpdate()->firstOrFail();
        $receivable->assertClaimStatusOpen();

        // The approver judged a change from from_claim_status_id; refuse if another path changed it since.
        if ((int) $receivable->claim_status_id !== (int) $request->from_claim_status_id) {
            throw ValidationException::withMessages([
                'claim_status' => 'The receivable claim status changed after this request was submitted. Reject it and submit a new request.',
            ]);
        }

        $fromStatus = $receivable->claimStatus?->code;

        $receivable->forceFill([
            'claim_status_id' => $request->to_claim_status_id,
        ])->save();

        $request->forceFill([
            'status' => ClaimStatusChangeRequest::STATUS_APPROVED,
            'approved_by' => $actor->id,
            'approved_at' => now(),
        ])->save();

        $this->stageLogger->log(
            receivable: $receivable,
            event: 'claim_status_update_approved',
            fromStatus: $fromStatus,
            toStatus: $request->toClaimStatus?->code,
            description: $notes ?: 'Claim status update approved.',
            actor: $actor,
            approvalRequest: $approvalRequest,
        );

        if ($request->toClaimStatus?->code === ClaimStatus::REJECTED_CODE) {
            $this->branchNotifier->notify(
                $receivable,
                'claim_rejected_by_insurer',
                'Klaim ditolak asuransi',
                'Klaim '.($receivable->claim_number ?: $receivable->loan_account_number)." atas nama {$receivable->customer_name} ({$receivable->loan_account_number}) ditolak oleh asuransi.\nAlasan: {$request->reason}",
            );
        }
    }

    /**
     * Manual Book 4.8: Tidak Dilanjutkan closes the claim; Ex-Gratia moves it to Proses Ex-Gratia until the outcome
     * is recorded. Claim status stays Ditolak either way, so CKPN keeps its 100% weight.
     */
    private function finalizeClaimFollowUp(ApprovalRequest $approvalRequest, User $actor, ?string $notes): void
    {
        $followUp = $approvalRequest->approvable;

        if (! $followUp instanceof ClaimFollowUp) {
            return;
        }

        ClaimFollowUpAction::assertClaimStillRejected($followUp);

        $followUp->forceFill([
            'status' => ClaimFollowUp::STATUS_APPROVED,
            'approved_by' => $actor->id,
            'approved_at' => now(),
        ])->save();

        $this->stageLogger->log(
            receivable: $followUp->insuranceReceivable,
            event: 'claim_follow_up_approved',
            toStatus: $followUp->decision,
            description: $notes ?: 'Tindak lanjut klaim ditolak ('.ClaimFollowUp::decisionOptions()[$followUp->decision].') disetujui Manajer Asuransi.',
            actor: $actor,
            approvalRequest: $approvalRequest,
        );
    }

    private function finalizeDocumentCompleteness(ApprovalRequest $approvalRequest, User $actor, ?string $notes): void
    {
        $receivable = $approvalRequest->approvable;

        if (! $receivable instanceof InsuranceReceivable) {
            return;
        }

        $receivable = InsuranceReceivable::query()->lockForUpdate()->findOrFail($receivable->id);

        if ($receivable->isTerminal() || ! app(ResolveClaimDocumentChecklist::class)->handle($receivable)->complete) {
            throw ValidationException::withMessages([
                'documents' => 'Every required document must be accepted before Dokumen Lengkap is approved.',
            ]);
        }

        // Stops reminders and expiry for this receivable.
        $receivable->forceFill(['documents_completed_at' => now()])->save();

        $this->stageLogger->log(
            receivable: $receivable,
            event: 'document_completeness_approved',
            description: $notes ?: 'Dokumen Lengkap disetujui Manajer Asuransi.',
            actor: $actor,
            approvalRequest: $approvalRequest,
        );
    }

    private function finalizeCkpnAdjustment(ApprovalRequest $approvalRequest, User $actor): void
    {
        $adjustment = $approvalRequest->approvable;

        if (! $adjustment instanceof CkpnAdjustment) {
            return;
        }

        $this->applyApprovedCkpnAdjustmentAction->handle($adjustment, $actor);
    }
}
