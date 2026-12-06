<?php

namespace App\Actions\ReceivablePayment;

use App\Models\ApprovalRequest;
use App\Models\GlToGlTransaction;
use App\Models\ReceivablePaymentRequest;
use App\Models\User;
use App\Services\Approval\ApprovalService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RejectReceivablePaymentRequestAction
{
    public function __construct(
        private readonly ApprovalService $approvalService,
    ) {}

    public function handle(ReceivablePaymentRequest $request, User $user, ?string $notes = null): ReceivablePaymentRequest
    {
        if (! $user->can('reject', $request)) {
            throw ValidationException::withMessages([
                'permission' => 'Only accounting approver can reject receivable payment requests.',
            ]);
        }

        // Same lock as execution, so a reject can never land while Core is being called.
        $lock = Cache::lock("receivable-payment-request:{$request->id}:approve", 120);

        if (! $lock->get()) {
            throw ValidationException::withMessages([
                'payment_request' => 'Receivable payment request is being processed. Try again after it finishes.',
            ]);
        }

        try {
            return $this->reject($request, $user, $notes);
        } finally {
            $lock->release();
        }
    }

    private function reject(ReceivablePaymentRequest $request, User $user, ?string $notes): ReceivablePaymentRequest
    {
        return DB::transaction(function () use ($request, $user, $notes): ReceivablePaymentRequest {
            $locked = ReceivablePaymentRequest::query()
                ->whereKey($request->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! $user->can('reject', $locked)) {
                throw ValidationException::withMessages([
                    'status' => 'Receivable payment request can no longer be rejected; it is now '.$locked->status.'.',
                ]);
            }

            if ($this->mayHavePosted($locked)) {
                throw ValidationException::withMessages([
                    'gl_to_gl_transaction' => 'A GL-to-GL for this request may have posted in Core. Resolve it instead of rejecting.',
                ]);
            }

            $approvalRequest = $locked->approvalRequest;

            if (! $approvalRequest instanceof ApprovalRequest || $approvalRequest->status !== ApprovalRequest::STATUS_SUBMITTED) {
                throw ValidationException::withMessages([
                    'approval' => 'Pending receivable payment approval request not found.',
                ]);
            }

            $this->approvalService->rejectCurrentStep($approvalRequest, $user, $notes);

            $locked->forceFill([
                'status' => ReceivablePaymentRequest::STATUS_REJECTED,
                'approver_notes' => $notes,
            ])->save();

            return $locked->refresh();
        });
    }

    private function mayHavePosted(ReceivablePaymentRequest $request): bool
    {
        return GlToGlTransaction::query()
            ->where('purpose', GlToGlTransaction::PURPOSE_RECEIVABLE_PAYMENT)
            ->where('receivable_payment_request_id', $request->id)
            ->lockForUpdate()
            ->get()
            ->contains(fn (GlToGlTransaction $attempt): bool => $attempt->isSatisfied() || ! $attempt->canRetry());
    }
}
