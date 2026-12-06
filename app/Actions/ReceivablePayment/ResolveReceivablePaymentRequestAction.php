<?php

namespace App\Actions\ReceivablePayment;

use App\Models\ApprovalRequest;
use App\Models\GlToGlTransaction;
use App\Models\InsuranceReceivable;
use App\Models\ReceivablePaymentRequest;
use App\Models\User;
use App\Services\Approval\ApprovalService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

class ResolveReceivablePaymentRequestAction
{
    public const CAPTURE_DIRECTORY = 'receivable-payment-resolutions';

    public function __construct(
        private readonly ExecuteReceivablePaymentRequestAction $executeAction,
        private readonly ApprovalService $approvalService,
    ) {}

    public function handle(
        ReceivablePaymentRequest $request,
        User $user,
        string $outcome,
        string $notes,
        string $capturePath,
    ): ReceivablePaymentRequest {
        if (! $user->can('resolve', $request)) {
            throw ValidationException::withMessages([
                'permission' => 'Only accounting approver can resolve receivable payment requests awaiting reconciliation.',
            ]);
        }

        if (! in_array($outcome, [GlToGlTransaction::RESOLUTION_OUTCOME_POSTED, GlToGlTransaction::RESOLUTION_OUTCOME_NOT_POSTED], true)) {
            throw ValidationException::withMessages(['outcome' => 'Choose whether Core posted the GL-to-GL.']);
        }

        if (trim($notes) === '') {
            throw ValidationException::withMessages(['notes' => 'Resolution notes are required.']);
        }

        if (! str_starts_with($capturePath, self::CAPTURE_DIRECTORY.'/')
            || str_contains($capturePath, '..')
            || ! Storage::disk(InsuranceReceivable::DOCUMENT_DISK)->exists($capturePath)) {
            throw ValidationException::withMessages(['capture' => 'Upload the Core transaction capture as evidence.']);
        }

        $approvalRequest = $request->approvalRequest;

        if (! $approvalRequest instanceof ApprovalRequest || ! $this->approvalService->canActOnCurrentStep($approvalRequest, $user)) {
            throw ValidationException::withMessages([
                'approval' => 'You cannot act on this receivable payment approval step.',
            ]);
        }

        // Same lock as execution: a request still waiting on Core cannot be resolved underneath it.
        $lock = Cache::lock("receivable-payment-request:{$request->id}:approve", 120);

        if (! $lock->get()) {
            throw ValidationException::withMessages([
                'payment_request' => 'Receivable payment request is still being processed.',
            ]);
        }

        try {
            $gl = $this->storeResolution($request, $user, $outcome, $notes, $capturePath);

            if ($outcome === GlToGlTransaction::RESOLUTION_OUTCOME_NOT_POSTED) {
                return $request->refresh();
            }

            try {
                return $this->executeAction->recordPayment($request->refresh(), $gl, $user, $notes);
            } catch (Throwable $exception) {
                // The Core confirmation is already stored; the request stays open for another resolve once the cause is fixed.
                $request->refresh()->forceFill([
                    'status' => ReceivablePaymentRequest::STATUS_RECONCILIATION_REQUIRED,
                    'last_error_message' => 'Core posting confirmed, but the payment could not be recorded: '
                        .($exception instanceof ValidationException ? collect($exception->errors())->flatten()->first() : $exception->getMessage()),
                ])->save();

                throw $exception;
            }
        } finally {
            $lock->release();
        }
    }

    private function storeResolution(ReceivablePaymentRequest $request, User $user, string $outcome, string $notes, string $capturePath): GlToGlTransaction
    {
        return DB::transaction(function () use ($request, $user, $outcome, $notes, $capturePath): GlToGlTransaction {
            $locked = ReceivablePaymentRequest::query()
                ->whereKey($request->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! $locked->canResolve()) {
                throw ValidationException::withMessages([
                    'status' => 'Only reconciliation-required requests, or processing requests with no Core answer for '
                        .ReceivablePaymentRequest::STALE_PROCESSING_MINUTES.' minutes, can be resolved.',
                ]);
            }

            $gl = GlToGlTransaction::query()
                ->where('purpose', GlToGlTransaction::PURPOSE_RECEIVABLE_PAYMENT)
                ->where('receivable_payment_request_id', $locked->id)
                ->lockForUpdate()
                ->latest('id')
                ->first();

            if (! $gl instanceof GlToGlTransaction) {
                throw ValidationException::withMessages([
                    'gl_to_gl_transaction' => 'No GL-to-GL attempt exists for this payment request.',
                ]);
            }

            if ($outcome === GlToGlTransaction::RESOLUTION_OUTCOME_NOT_POSTED && $gl->status === GlToGlTransaction::STATUS_SUCCESS) {
                throw ValidationException::withMessages([
                    'outcome' => 'Core already confirmed this GL-to-GL as posted; resolve it as posted.',
                ]);
            }

            // Core may still be processing an ambiguous answer (e.g. 07); an empty Core check is only trustworthy after it settles.
            if ($outcome === GlToGlTransaction::RESOLUTION_OUTCOME_NOT_POSTED
                && $gl->created_at?->gt(now()->subMinutes(ReceivablePaymentRequest::STALE_PROCESSING_MINUTES)) !== false) {
                throw ValidationException::withMessages([
                    'outcome' => 'Core may still post this GL-to-GL. Check Core again after '
                        .$gl->created_at?->addMinutes(ReceivablePaymentRequest::STALE_PROCESSING_MINUTES)->format('H:i')
                        .' before resolving it as not posted.',
                ]);
            }

            $posted = $outcome === GlToGlTransaction::RESOLUTION_OUTCOME_POSTED;
            $gl->forceFill([
                'status' => $posted ? GlToGlTransaction::STATUS_SUCCESS : GlToGlTransaction::STATUS_FAILED,
                'resolution_status' => GlToGlTransaction::RESOLUTION_STATUS_RESOLVED_MANUALLY,
                'resolution_outcome' => $outcome,
                'resolution_reason' => 'Manual Core outcome reconciliation with Core transaction capture.',
                'resolution_payload' => [
                    'capture_disk' => InsuranceReceivable::DOCUMENT_DISK,
                    'capture_path' => $capturePath,
                ],
                'resolution_notes' => $notes,
                'resolved_by' => $user->id,
                'resolved_at' => now(),
            ])->save();

            $locked->forceFill($posted
                ? ['status' => ReceivablePaymentRequest::STATUS_RECONCILIATION_REQUIRED, 'gl_to_gl_transaction_id' => $gl->id]
                : ['status' => ReceivablePaymentRequest::STATUS_GL_FAILED, 'last_error_message' => "Resolved as not posted in Core: {$notes}"])
                ->save();

            return $gl->refresh();
        });
    }
}
