<?php

namespace App\Support\Dashboard;

use App\Filament\Resources\ApprovalQueues\Schemas\ApprovalQueueDetailsSchema;
use App\Filament\Resources\InsuranceReceivables\InsuranceReceivableResource;
use App\Models\ApprovalRequest;
use App\Models\ApprovalStep;
use App\Models\CkpnAgeBucket;
use App\Models\InsuranceReceivable;
use App\Services\Approval\ApprovalService;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Receivable aggregates shared by the dashboard widgets.
 *
 * Every query starts from the receivable resource's scoped query, so a branch user
 * only ever aggregates records they could open in the receivable list.
 */
class ReceivableDashboard
{
    /** Formation workflow, in order: branch maker → initial approval → IT confirmation → accounting. */
    public const ACTIVE_STATUSES = [
        InsuranceReceivable::WORKFLOW_STATUS_DRAFT,
        InsuranceReceivable::WORKFLOW_STATUS_RETURNED_TO_BRANCH_MAKER,
        InsuranceReceivable::WORKFLOW_STATUS_SUBMITTED,
        InsuranceReceivable::WORKFLOW_STATUS_COLLECTABILITY_CONFIRMATION_PENDING,
        InsuranceReceivable::WORKFLOW_STATUS_ACCOUNTING_VALIDATION,
    ];

    public const EARLY_TERMINATION_STATUSES = [
        InsuranceReceivable::WORKFLOW_STATUS_MANUAL_EARLY_TERMINATION_PENDING,
        InsuranceReceivable::WORKFLOW_STATUS_MANUAL_EARLY_TERMINATION_SUBMITTED,
    ];

    /**
     * @return Builder<InsuranceReceivable>
     */
    public static function receivables(): Builder
    {
        return InsuranceReceivableResource::getEloquentQuery();
    }

    /**
     * @return array{amount: float, debtors: int}
     */
    public static function outstanding(): array
    {
        $row = self::receivables()
            ->where('remaining_receivable_amount', '>', 0)
            ->selectRaw('count(*) as debtors, coalesce(sum(remaining_receivable_amount), 0) as amount')
            ->toBase()
            ->first();

        return ['amount' => (float) $row->amount, 'debtors' => (int) $row->debtors];
    }

    /**
     * @return Collection<string, int> workflow_status => count, for active and early-termination statuses
     */
    public static function statusCounts(): Collection
    {
        return self::receivables()
            ->whereIn('workflow_status', [...self::ACTIVE_STATUSES, ...self::EARLY_TERMINATION_STATUSES])
            ->selectRaw('workflow_status, count(*) as total')
            ->groupBy('workflow_status')
            ->toBase()
            ->pluck('total', 'workflow_status')
            ->map(fn ($total): int => (int) $total);
    }

    /**
     * Submitted receivables grouped by the initial-approval step they are waiting on.
     *
     * @return Collection<string, int> role_name => count
     */
    public static function initialApprovalStepCounts(): Collection
    {
        return ApprovalStep::query()
            ->currentPending()
            ->join('approval_requests', 'approval_requests.id', '=', 'approval_steps.approval_request_id')
            ->where('approval_requests.workflow_code', ApprovalRequest::WORKFLOW_CLAIM_SUBMISSION_BRANCH)
            ->where('approval_requests.status', ApprovalRequest::STATUS_SUBMITTED)
            ->where('approval_requests.approvable_type', (new InsuranceReceivable)->getMorphClass())
            ->whereIn('approval_requests.approvable_id', self::receivables()
                ->where('workflow_status', InsuranceReceivable::WORKFLOW_STATUS_SUBMITTED)
                ->select('insurance_receivables.id'))
            ->selectRaw('approval_steps.role_name, count(*) as total')
            ->groupBy('approval_steps.role_name')
            ->toBase()
            ->pluck('total', 'role_name')
            ->map(fn ($total): int => (int) $total);
    }

    /**
     * @return list<array{label: string, hint: string, count: int, url: string|null, note: string|null}>
     */
    public static function pipeline(): array
    {
        $statuses = self::statusCounts();
        $steps = self::initialApprovalStepCounts();
        $count = fn (string ...$status): int => collect($status)->sum(fn (string $s): int => $statuses[$s] ?? 0);
        $returned = $count(InsuranceReceivable::WORKFLOW_STATUS_RETURNED_TO_BRANCH_MAKER);

        $approvalStages = collect(app(ApprovalService::class)->workflowSteps(ApprovalRequest::WORKFLOW_CLAIM_SUBMISSION_BRANCH))
            ->pluck('role_name')
            ->map(fn (?string $role): array => [
                'label' => ApprovalQueueDetailsSchema::roleLabel($role),
                'hint' => 'Initial approval',
                'count' => $steps[$role] ?? 0,
                // The list cannot filter by approval step, so these stages are not linked.
                'url' => null,
                'note' => null,
            ])
            ->all();

        return [
            [
                'label' => 'Branch Maker',
                'hint' => 'Draft / returned',
                'count' => $count(InsuranceReceivable::WORKFLOW_STATUS_DRAFT, InsuranceReceivable::WORKFLOW_STATUS_RETURNED_TO_BRANCH_MAKER),
                'url' => self::listUrl(InsuranceReceivable::WORKFLOW_STATUS_DRAFT, InsuranceReceivable::WORKFLOW_STATUS_RETURNED_TO_BRANCH_MAKER),
                'note' => $returned > 0 ? "{$returned} returned" : null,
            ],
            ...$approvalStages,
            [
                'label' => 'IT / RPA',
                'hint' => 'Collectability 5 & OPER',
                'count' => $count(InsuranceReceivable::WORKFLOW_STATUS_COLLECTABILITY_CONFIRMATION_PENDING),
                'url' => self::listUrl(InsuranceReceivable::WORKFLOW_STATUS_COLLECTABILITY_CONFIRMATION_PENDING),
                'note' => null,
            ],
            [
                'label' => 'Accounting',
                'hint' => 'Accounting validation',
                'count' => $count(InsuranceReceivable::WORKFLOW_STATUS_ACCOUNTING_VALIDATION),
                'url' => self::listUrl(InsuranceReceivable::WORKFLOW_STATUS_ACCOUNTING_VALIDATION),
                'note' => null,
            ],
        ];
    }

    /**
     * Outstanding split by the configured CKPN age buckets (whole months since formation date, as of today).
     *
     * @return list<array{label: string, amount: float, count: int}>
     */
    public static function aging(): array
    {
        $buckets = CkpnAgeBucket::query()->where('is_active', true)->orderBy('min_months')->get();
        $query = self::receivables()->where('remaining_receivable_amount', '>', 0)->toBase();
        $today = today();

        foreach ($buckets as $i => $bucket) {
            // age in [min, max] months ⇔ formation date in (today − (max + 1) months, today − min months].
            // Compared as "< next day" so it also matches dates stored with a time part.
            $conditions = ['receivable_formation_date is not null'];
            $bindings = [];

            if ($bucket->min_months !== null) {
                $conditions[] = 'receivable_formation_date < ?';
                $bindings[] = $today->copy()->subMonthsNoOverflow($bucket->min_months)->addDay()->toDateString();
            }

            if ($bucket->max_months !== null) {
                $conditions[] = 'receivable_formation_date >= ?';
                $bindings[] = $today->copy()->subMonthsNoOverflow($bucket->max_months + 1)->addDay()->toDateString();
            }

            $when = implode(' and ', $conditions);
            $query->selectRaw(
                "coalesce(sum(case when {$when} then remaining_receivable_amount else 0 end), 0) as amount_{$i}, "
                ."coalesce(sum(case when {$when} then 1 else 0 end), 0) as count_{$i}",
                [...$bindings, ...$bindings],
            );
        }

        $query->selectRaw('coalesce(sum(case when receivable_formation_date is null then remaining_receivable_amount else 0 end), 0) as amount_unknown, '
            .'coalesce(sum(case when receivable_formation_date is null then 1 else 0 end), 0) as count_unknown');

        $row = $query->first();
        $rows = $buckets->values()->map(fn (CkpnAgeBucket $bucket, int $i): array => [
            'label' => $bucket->name,
            'amount' => (float) $row->{"amount_{$i}"},
            'count' => (int) $row->{"count_{$i}"},
        ])->all();

        if ((int) $row->count_unknown > 0) {
            $rows[] = ['label' => 'No formation date', 'amount' => (float) $row->amount_unknown, 'count' => (int) $row->count_unknown];
        }

        return $rows;
    }

    /** "08:42" for today, "1 Nov 08:42" otherwise. */
    public static function timeLabel(?CarbonInterface $at): string
    {
        return match (true) {
            $at === null => '-',
            $at->isToday() => $at->format('H:i'),
            default => $at->translatedFormat('j M H:i'),
        };
    }

    public static function listUrl(string ...$workflowStatuses): string
    {
        return InsuranceReceivableResource::getUrl('index', ['filters' => ['workflow_status' => ['values' => $workflowStatuses]]]);
    }
}
