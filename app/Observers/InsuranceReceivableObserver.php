<?php

namespace App\Observers;

use App\Actions\InsuranceReceivable\DocumentCompletenessAction;
use App\Models\InsuranceReceivable;
use App\Services\InsuranceReceivable\InsuranceReceivableInquiryDispatcher;
use App\Services\InsuranceReceivable\InsuranceReceivableStageLogger;

class InsuranceReceivableObserver
{
    public function saving(InsuranceReceivable $insuranceReceivable): void
    {
        if (! $insuranceReceivable->isLegacyOrigin()
            && $insuranceReceivable->isDirty('workflow_status')
            && $insuranceReceivable->workflow_status === InsuranceReceivable::WORKFLOW_STATUS_RETURNED_TO_BRANCH_MAKER) {
            $insuranceReceivable->forceFill([
                'contract_outstanding_amount' => null,
                'contract_outstanding_requested_as_of' => null,
                'contract_outstanding_as_of' => null,
                'contract_outstanding_product_code' => null,
                'contract_outstanding_trx_type' => null,
                'contract_outstanding_api_log_id' => null,
            ]);
        }
    }

    /**
     * Status Klaim follows every saved change (workflow, documents, registration, decision, payment).
     */
    public function saved(InsuranceReceivable $insuranceReceivable): void
    {
        $insuranceReceivable->refreshClaimLifecycleStatus();
    }

    public function created(InsuranceReceivable $insuranceReceivable): void
    {
        app(InsuranceReceivableStageLogger::class)->log(
            receivable: $insuranceReceivable,
            event: 'record_created',
            fromStatus: null,
            toStatus: $insuranceReceivable->workflow_status,
            description: 'Insurance receivable draft created.',
            actor: $insuranceReceivable->creator,
        );
    }

    public function updated(InsuranceReceivable $insuranceReceivable): void
    {
        if ($insuranceReceivable->isWorkflowOrigin()) {
            $this->syncDocumentCompleteness($insuranceReceivable);
        }

        if (! $insuranceReceivable->wasChanged('loan_account_number')) {
            return;
        }

        if (! in_array($insuranceReceivable->workflow_status, [
            InsuranceReceivable::WORKFLOW_STATUS_DRAFT,
            InsuranceReceivable::WORKFLOW_STATUS_RETURNED_TO_BRANCH_MAKER,
        ], true)) {
            return;
        }

        if (! in_array($insuranceReceivable->system_status, [
            null,
            InsuranceReceivable::SYSTEM_STATUS_INQUIRY_FAILED,
            InsuranceReceivable::SYSTEM_STATUS_REINQUIRY_REQUIRED,
            InsuranceReceivable::SYSTEM_STATUS_INQUIRY_COMPLETED,
        ], true)) {
            return;
        }

        if ($insuranceReceivable->isTerminal()) {
            return;
        }

        /** @var InsuranceReceivableInquiryDispatcher $dispatcher */
        $dispatcher = app(InsuranceReceivableInquiryDispatcher::class);
        $dispatcher->dispatch($insuranceReceivable, 'inquiry_requeued');
    }

    /**
     * Every path that changes the required set or ends the receivable goes through here (Manual Book 4.3).
     */
    private function syncDocumentCompleteness(InsuranceReceivable $insuranceReceivable): void
    {
        $action = app(DocumentCompletenessAction::class);

        if ($insuranceReceivable->wasChanged('workflow_status') && $insuranceReceivable->isTerminal()) {
            $action->closeForTerminal($insuranceReceivable);

            return;
        }

        if ($insuranceReceivable->wasChanged(['death_document_condition', 'insurance_company_id', 'date_of_death'])) {
            $action->reopenIfStale($insuranceReceivable);
        }
    }
}
