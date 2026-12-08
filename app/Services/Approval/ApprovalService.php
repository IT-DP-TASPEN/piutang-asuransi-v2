<?php

namespace App\Services\Approval;

use App\Models\ApprovalRequest;
use App\Models\ApprovalStep;
use App\Models\ClaimFollowUp;
use App\Models\InsuranceReceivable;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ApprovalService
{
    public function __construct(
        private readonly ApprovalFinalizationService $finalizationService,
    ) {}

    /**
     * @var array<string, list<array{role_name: string|null}>>
     */
    private const WORKFLOW_STEPS = [
        ApprovalRequest::WORKFLOW_CLAIM_SUBMISSION_BRANCH => [
            ['role_name' => 'branch_approver'],
            ['role_name' => 'business_maker'],
            ['role_name' => 'business_approver'],
            ['role_name' => 'insurance_maker'],
            ['role_name' => 'insurance_approver'],
        ],
        ApprovalRequest::WORKFLOW_IT_RECEIVABLE_FORMATION => [
            ['role_name' => 'it_maker'],
            ['role_name' => 'it_approver'],
        ],
        ApprovalRequest::WORKFLOW_ACCOUNTING_RECEIVABLE_VALIDATION => [
            ['role_name' => 'accounting_maker'],
            ['role_name' => 'accounting_approver'],
        ],
        ApprovalRequest::WORKFLOW_MANUAL_EARLY_TERMINATION_VERIFICATION => [
            ['role_name' => 'accounting_approver'],
        ],
        // Staf Asuransi records the insurer decision; Manajer Asuransi approves it (Manual Book 4.6-4.8).
        ApprovalRequest::WORKFLOW_CLAIM_STATUS_UPDATE => [
            ['role_name' => 'insurance_approver'],
        ],
        ApprovalRequest::WORKFLOW_CLAIM_FOLLOW_UP => [
            ['role_name' => 'insurance_approver'],
        ],
        ApprovalRequest::WORKFLOW_MONTHLY_CKPN_WORKPAPER => [
            ['role_name' => 'accounting_approver'],
        ],
        ApprovalRequest::WORKFLOW_CKPN_ADJUSTMENT => [
            ['role_name' => 'accounting_approver'],
        ],
        ApprovalRequest::WORKFLOW_RECEIVABLE_PAYMENT => [
            ['role_name' => 'accounting_approver'],
        ],
        // Staf Asuransi submits the declaration, so maker-checker leaves only Manajer Asuransi as a step.
        ApprovalRequest::WORKFLOW_DOCUMENT_COMPLETENESS => [
            ['role_name' => 'insurance_approver'],
        ],
    ];

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function submit(Model $approvable, string $workflowCode, User $actor, ?string $notes = null, array $metadata = []): ApprovalRequest
    {
        $steps = $this->workflowSteps($workflowCode);

        return DB::transaction(function () use ($approvable, $workflowCode, $actor, $notes, $steps, $metadata): ApprovalRequest {
            $activeRequest = $this->latestActiveRequest($approvable, $workflowCode);

            if ($activeRequest instanceof ApprovalRequest) {
                throw ValidationException::withMessages([
                    'approval' => 'Active approval request already exists.',
                ]);
            }

            /** @var ApprovalRequest $request */
            $request = $approvable->approvalRequests()->create([
                'workflow_code' => $workflowCode,
                'status' => ApprovalRequest::STATUS_SUBMITTED,
                'submitted_by' => $actor->id,
                'submitted_at' => now(),
            ]);

            foreach ($steps as $index => $step) {
                $request->steps()->create([
                    'step_order' => $index + 1,
                    'role_name' => $step['role_name'],
                    'status' => ApprovalStep::STATUS_PENDING,
                ]);
            }

            $this->writeLog($request, $actor, 'submitted', $notes, $metadata);

            return $request->refresh();
        });
    }

    public function approveCurrentStep(ApprovalRequest $request, User $actor, ?string $notes = null): ApprovalRequest
    {
        return DB::transaction(function () use ($request, $actor, $notes): ApprovalRequest {
            $request = ApprovalRequest::query()
                ->whereKey($request->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $step = $this->currentPendingStep($request);
            $this->assertCanActOnStep($step, $actor);

            $step->forceFill([
                'status' => ApprovalStep::STATUS_APPROVED,
                'acted_by' => $actor->id,
                'acted_at' => now(),
                'notes' => $notes,
            ])->save();

            $this->writeLog($request, $actor, 'approved_step', $notes, [
                'step_id' => $step->id,
                'step_order' => $step->step_order,
                'role_name' => $step->role_name,
            ]);

            if (! $request->steps()->where('status', ApprovalStep::STATUS_PENDING)->exists()) {
                $request->forceFill([
                    'status' => ApprovalRequest::STATUS_APPROVED,
                    'final_approved_at' => now(),
                ])->save();

                $this->writeLog($request, $actor, 'approved', $notes);
                $this->finalizationService->finalize($request, $actor, $notes);
            }

            $this->refreshClaimLifecycleStatus($request);

            return $request->refresh();
        });
    }

    public function rejectCurrentStep(ApprovalRequest $request, User $actor, ?string $notes = null): ApprovalRequest
    {
        return $this->completeCurrentStep(
            request: $request,
            actor: $actor,
            stepStatus: ApprovalStep::STATUS_REJECTED,
            requestStatus: ApprovalRequest::STATUS_REJECTED,
            action: 'rejected',
            notes: $notes,
        );
    }

    public function returnCurrentStep(ApprovalRequest $request, User $actor, ?string $notes = null): ApprovalRequest
    {
        return $this->completeCurrentStep(
            request: $request,
            actor: $actor,
            stepStatus: ApprovalStep::STATUS_RETURNED,
            requestStatus: ApprovalRequest::STATUS_RETURNED,
            action: 'returned',
            notes: $notes,
        );
    }

    /**
     * Sends the request back one step: the earlier step is pending again and the request stays submitted.
     */
    public function returnToPreviousStep(ApprovalRequest $request, User $actor, string $notes): ApprovalRequest
    {
        return DB::transaction(function () use ($request, $actor, $notes): ApprovalRequest {
            $request = ApprovalRequest::query()
                ->whereKey($request->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $step = $this->currentPendingStep($request);
            $this->assertCanActOnStep($step, $actor);
            $previous = $this->previousStep($step);

            if (! $previous instanceof ApprovalStep) {
                throw ValidationException::withMessages([
                    'approval' => 'This is the first approval step; there is no previous step to return to.',
                ]);
            }

            $previous->forceFill([
                'status' => ApprovalStep::STATUS_PENDING,
                'acted_by' => null,
                'acted_at' => null,
                'notes' => null,
            ])->save();

            $this->writeLog($request, $actor, 'returned_to_previous_step', $notes, [
                'step_id' => $step->id,
                'step_order' => $step->step_order,
                'role_name' => $step->role_name,
                'to_step_id' => $previous->id,
                'to_step_order' => $previous->step_order,
                'to_role_name' => $previous->role_name,
            ]);

            $this->refreshClaimLifecycleStatus($request);

            return $request->refresh();
        });
    }

    public function canReturnToPreviousStep(ApprovalRequest $request, User $actor): bool
    {
        return $this->canActOnCurrentStep($request, $actor)
            && $this->previousStep($this->currentPendingStep($request)) instanceof ApprovalStep;
    }

    private function previousStep(ApprovalStep $step): ?ApprovalStep
    {
        return $step->approvalRequest->steps()
            ->where('step_order', '<', $step->step_order)
            ->where('status', ApprovalStep::STATUS_APPROVED)
            ->orderByDesc('step_order')
            ->first();
    }

    public function latestActiveRequest(Model $approvable, ?string $workflowCode = null): ?ApprovalRequest
    {
        return $approvable->approvalRequests()
            ->when(
                $workflowCode,
                fn ($query) => $query->where('workflow_code', $workflowCode),
                // Document completeness runs in parallel; a lookup without a code means the main flow.
                fn ($query) => $query->where('workflow_code', '!=', ApprovalRequest::WORKFLOW_DOCUMENT_COMPLETENESS),
            )
            ->where('status', ApprovalRequest::STATUS_SUBMITTED)
            ->latest('id')
            ->first();
    }

    public function currentPendingStep(ApprovalRequest $request): ApprovalStep
    {
        if ($request->status !== ApprovalRequest::STATUS_SUBMITTED) {
            throw ValidationException::withMessages([
                'approval' => 'Approval request is not submitted.',
            ]);
        }

        $step = $request->steps()
            ->where('status', ApprovalStep::STATUS_PENDING)
            ->orderBy('step_order')
            ->first();

        if (! $step instanceof ApprovalStep) {
            throw ValidationException::withMessages([
                'approval' => 'No pending approval step found.',
            ]);
        }

        return $step;
    }

    public function canActOnCurrentStep(ApprovalRequest $request, User $actor): bool
    {
        if ($request->status !== ApprovalRequest::STATUS_SUBMITTED) {
            return false;
        }

        $step = $request->steps()
            ->where('status', ApprovalStep::STATUS_PENDING)
            ->orderBy('step_order')
            ->first();

        return $step instanceof ApprovalStep && $this->canActOnStep($step, $actor);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function writeLog(ApprovalRequest $request, User $actor, string $action, ?string $notes = null, array $metadata = []): void
    {
        $request->logs()->create([
            'actor_id' => $actor->id,
            'action' => $action,
            'notes' => $notes,
            'metadata' => $metadata ?: null,
        ]);
    }

    private function completeCurrentStep(
        ApprovalRequest $request,
        User $actor,
        string $stepStatus,
        string $requestStatus,
        string $action,
        ?string $notes = null,
    ): ApprovalRequest {
        return DB::transaction(function () use ($request, $actor, $stepStatus, $requestStatus, $action, $notes): ApprovalRequest {
            $request = ApprovalRequest::query()
                ->whereKey($request->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $step = $this->currentPendingStep($request);
            $this->assertCanActOnStep($step, $actor);

            $step->forceFill([
                'status' => $stepStatus,
                'acted_by' => $actor->id,
                'acted_at' => now(),
                'notes' => $notes,
            ])->save();

            $request->forceFill([
                'status' => $requestStatus,
            ])->save();

            $this->writeLog($request, $actor, $action, $notes, [
                'step_id' => $step->id,
                'step_order' => $step->step_order,
                'role_name' => $step->role_name,
            ]);

            $this->refreshClaimLifecycleStatus($request);

            return $request->refresh();
        });
    }

    /**
     * Approval steps change Status Klaim without saving the receivable (e.g. Pinca approved: Verifikasi Internal).
     */
    private function refreshClaimLifecycleStatus(ApprovalRequest $request): void
    {
        $receivableId = match ($request->approvable_type) {
            (new InsuranceReceivable)->getMorphClass() => $request->approvable_id,
            (new ClaimFollowUp)->getMorphClass() => ClaimFollowUp::query()->whereKey($request->approvable_id)->value('insurance_receivable_id'),
            default => null,
        };

        if ($receivableId !== null) {
            InsuranceReceivable::query()->find($receivableId)?->refreshClaimLifecycleStatus();
        }
    }

    /**
     * @return list<array{role_name: string|null}>
     */
    public function workflowSteps(string $workflowCode): array
    {
        $steps = self::WORKFLOW_STEPS[$workflowCode] ?? null;

        if ($steps === null) {
            throw ValidationException::withMessages([
                'workflow_code' => "Workflow {$workflowCode} is not configured.",
            ]);
        }

        return $steps;
    }

    private function assertCanActOnStep(ApprovalStep $step, User $actor): void
    {
        if ($this->canActOnStep($step, $actor)) {
            return;
        }

        if ($this->isOwnRequest($step, $actor)) {
            throw ValidationException::withMessages([
                'approval' => 'You cannot approve a request you submitted or already acted on.',
            ]);
        }

        if ($step->assigned_user_id !== null && $step->assigned_user_id !== $actor->id) {
            throw ValidationException::withMessages([
                'approval' => 'Approval step is assigned to another user.',
            ]);
        }

        if ($step->role_name !== null && ! $actor->hasRole($step->role_name)) {
            throw ValidationException::withMessages([
                'approval' => "Approval step requires role {$step->role_name}.",
            ]);
        }
    }

    private function canActOnStep(ApprovalStep $step, User $actor): bool
    {
        if ($actor->hasRole('super_admin')) {
            return true;
        }

        if ($this->isOwnRequest($step, $actor)) {
            return false;
        }

        if ($step->assigned_user_id !== null && $step->assigned_user_id !== $actor->id) {
            return false;
        }

        return $step->role_name === null || $actor->hasRole($step->role_name);
    }

    /**
     * Maker-checker: the submitter and earlier-step actors cannot act again. super_admin is exempt by design.
     */
    private function isOwnRequest(ApprovalStep $step, User $actor): bool
    {
        if ($actor->hasRole('super_admin')) {
            return false;
        }

        $request = $step->approvalRequest;

        return (int) $request->submitted_by === $actor->id
            || $request->steps()->where('acted_by', $actor->id)->exists();
    }
}
