<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\ApiIntegrationLogs\ApiIntegrationLogResource;
use App\Filament\Resources\ApprovalQueues\ApprovalQueueResource;
use App\Filament\Resources\GlToGlTransactions\GlToGlTransactionResource;
use App\Filament\Resources\InsuranceReceivables\InsuranceReceivableResource;
use App\Models\ApiIntegrationLog;
use App\Models\GlToGlTransaction;
use App\Models\InsuranceReceivable;
use App\Models\ReceivablePaymentRequest;
use App\Models\User;
use App\Support\Dashboard\ReceivableDashboard;
use Filament\Widgets\Widget;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Exceptions and pending actions for the current user. Each check runs only for the roles
 * that could already see that data, and an item is listed only when its count is non-zero.
 */
class NeedsAttentionWidget extends Widget
{
    protected static ?int $sort = 3;

    protected string $view = 'filament.dashboard.needs-attention';

    private const ACCOUNTING_ROLES = ['accounting_maker', 'accounting_approver', 'super_admin'];

    private const IT_ROLES = ['it_maker', 'it_approver', 'super_admin'];

    /** @var list<string> */
    private array $checked = [];

    public static function canView(): bool
    {
        return auth()->user() instanceof User;
    }

    protected function getViewData(): array
    {
        /** @var User $user */
        $user = auth()->user();
        $canSeeReceivables = InsuranceReceivableResource::canViewAny();
        $this->checked = [];

        $items = array_values(array_filter([
            ApprovalQueueResource::canViewAny() ? $this->approvals($user) : null,
            $canSeeReceivables ? $this->receivableErrors() : null,
            $user->hasAnyRole(self::IT_ROLES) ? $this->apiFailures() : null,
            $user->hasAnyRole(self::ACCOUNTING_ROLES) ? $this->glReconciliation() : null,
            $user->hasAnyRole(self::ACCOUNTING_ROLES) ? $this->paymentRequests() : null,
            $user->hasAnyRole(self::IT_ROLES) && $canSeeReceivables ? $this->collectability() : null,
            $user->hasAnyRole(self::IT_ROLES) && $canSeeReceivables ? $this->itApproval() : null,
            $user->can('Create:InsuranceReceivable') && $canSeeReceivables ? $this->returned() : null,
        ]));

        usort($items, fn (array $a, array $b): int => ($a['severity'] === 'danger' ? 0 : 1) <=> ($b['severity'] === 'danger' ? 0 : 1));

        return ['items' => $items, 'checked' => $this->checked];
    }

    private function approvals(User $user): ?array
    {
        $this->checked[] = 'your approvals';
        $waiting = ApprovalQueueResource::scopeToMyPending(ApprovalQueueResource::getEloquentQuery(), $user)
            ->reorder()
            ->selectRaw('workflow_code, count(*) as total')
            ->groupBy('workflow_code')
            ->toBase()
            ->pluck('total', 'workflow_code');

        if ($waiting->isEmpty()) {
            return null;
        }

        $labels = ApprovalQueueResource::workflowOptions();

        return [
            'severity' => 'warning',
            'title' => Str::plural('request', (int) $waiting->sum(), prependCount: true).' waiting for your approval',
            'entries' => $waiting->map(fn ($total, string $code): array => ['text' => $labels[$code] ?? $code, 'meta' => (string) $total, 'url' => null])->values()->all(),
            'url' => ApprovalQueueResource::getUrl('index'),
            'action' => 'Open queue',
        ];
    }

    private function receivableErrors(): ?array
    {
        $this->checked[] = 'receivable errors';
        $failing = ReceivableDashboard::receivables()->whereNotNull('last_error_message');
        $total = (clone $failing)->count();

        if ($total === 0) {
            return null;
        }

        $latest = $failing
            ->latest('updated_at')
            ->limit(5)
            ->get(['id', 'customer_name', 'loan_account_number', 'last_error_message', 'updated_at']);

        return [
            'severity' => 'danger',
            'title' => Str::plural('receivable', $total, prependCount: true).' with a failed RPA / core call',
            'entries' => $latest->map(fn (InsuranceReceivable $receivable): array => [
                'text' => ($receivable->customer_name ?: $receivable->loan_account_number).' — '.Str::limit((string) $receivable->last_error_message, 90),
                'meta' => ReceivableDashboard::timeLabel($receivable->updated_at),
                'url' => InsuranceReceivableResource::getUrl('view', ['record' => $receivable]),
            ])->all(),
            'url' => null,
            'action' => $total > 5 ? 'Showing latest 5' : null,
        ];
    }

    private function apiFailures(): ?array
    {
        $this->checked[] = 'API calls (24h)';
        $failures = ApiIntegrationLog::query()
            ->where('is_success', false)
            ->where('requested_at', '>=', now()->subDay())
            ->selectRaw('service_name, count(*) as total, max(requested_at) as last_at, max(id) as last_id')
            ->groupBy('service_name')
            ->toBase()
            ->get();

        if ($failures->isEmpty()) {
            return null;
        }

        $canOpen = ApiIntegrationLogResource::canViewAny();

        return [
            'severity' => 'danger',
            'title' => Str::plural('API failure', (int) $failures->sum('total'), prependCount: true).' in the last 24 hours',
            'entries' => $failures->map(fn (object $row): array => [
                'text' => "{$row->service_name}: {$row->total}",
                'meta' => 'last '.ReceivableDashboard::timeLabel(Carbon::parse($row->last_at)),
                'url' => $canOpen ? ApiIntegrationLogResource::getUrl('view', ['record' => $row->last_id]) : null,
            ])->all(),
            'url' => $canOpen ? ApiIntegrationLogResource::getUrl('index') : null,
            'action' => $canOpen ? 'API logs' : null,
        ];
    }

    private function glReconciliation(): ?array
    {
        $this->checked[] = 'GL reconciliation';
        $total = GlToGlTransaction::query()
            ->where('resolution_status', GlToGlTransaction::RESOLUTION_STATUS_RECONCILIATION_REQUIRED)
            ->count();

        if ($total === 0) {
            return null;
        }

        $canOpen = GlToGlTransactionResource::canAccess();

        return [
            'severity' => 'danger',
            'title' => Str::plural('GL-to-GL transaction', $total, prependCount: true).' awaiting reconciliation',
            'detail' => 'Unknown or mismatched core result',
            'url' => $canOpen ? GlToGlTransactionResource::getUrl('index', ['filters' => ['resolution_status' => ['value' => GlToGlTransaction::RESOLUTION_STATUS_RECONCILIATION_REQUIRED]]]) : null,
            'action' => $canOpen ? 'Review' : null,
        ];
    }

    private function paymentRequests(): ?array
    {
        $this->checked[] = 'payment requests';
        $open = ReceivablePaymentRequest::query()
            ->whereIn('status', ReceivablePaymentRequest::openStatuses())
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->toBase()
            ->pluck('total', 'status');

        if ($open->isEmpty()) {
            return null;
        }

        $labels = ReceivablePaymentRequest::statusOptions();
        $failed = ($open[ReceivablePaymentRequest::STATUS_VALIDATION_FAILED] ?? 0)
            + ($open[ReceivablePaymentRequest::STATUS_GL_FAILED] ?? 0)
            + ($open[ReceivablePaymentRequest::STATUS_RECONCILIATION_REQUIRED] ?? 0);

        return [
            'severity' => $failed > 0 ? 'danger' : 'warning',
            'title' => Str::plural('open payment request', (int) $open->sum(), prependCount: true),
            'detail' => $open->map(fn ($total, string $status): string => ($labels[$status] ?? $status).": {$total}")->implode(' · '),
            'url' => ApprovalQueueResource::canViewAny() ? ApprovalQueueResource::getUrl('index') : null,
            'action' => ApprovalQueueResource::canViewAny() ? 'Open queue' : null,
        ];
    }

    private function collectability(): ?array
    {
        $this->checked[] = 'collectability confirmation';
        $total = ReceivableDashboard::receivables()
            ->where('workflow_status', InsuranceReceivable::WORKFLOW_STATUS_COLLECTABILITY_CONFIRMATION_PENDING)
            ->whereNot(fn ($query) => $query->awaitingItApproval())
            ->count();

        return $total === 0 ? null : [
            'severity' => 'warning',
            'title' => Str::plural('receivable', $total, prependCount: true).' pending collectability confirmation',
            'detail' => 'Confirm kolek 5 and branch OPER repayment account',
            'url' => ReceivableDashboard::listUrl(InsuranceReceivable::WORKFLOW_STATUS_COLLECTABILITY_CONFIRMATION_PENDING),
            'action' => 'Review',
        ];
    }

    private function itApproval(): ?array
    {
        $this->checked[] = 'IT approval';
        $total = ReceivableDashboard::receivables()->awaitingItApproval()->count();

        return $total === 0 ? null : [
            'severity' => 'warning',
            'title' => Str::plural('receivable', $total, prependCount: true).' waiting for IT approval',
            'detail' => 'Staf IT verified kolek 5 and OPER; Asmen/Manajer IT to approve',
            'url' => ApprovalQueueResource::canViewAny() ? ApprovalQueueResource::getUrl('index') : null,
            'action' => ApprovalQueueResource::canViewAny() ? 'Open queue' : null,
        ];
    }

    private function returned(): ?array
    {
        $this->checked[] = 'returned receivables';
        $total = ReceivableDashboard::receivables()
            ->where('workflow_status', InsuranceReceivable::WORKFLOW_STATUS_RETURNED_TO_BRANCH_MAKER)
            ->count();

        return $total === 0 ? null : [
            'severity' => 'warning',
            'title' => Str::plural('receivable', $total, prependCount: true).' returned to branch maker',
            'detail' => 'Revise and resubmit',
            'url' => ReceivableDashboard::listUrl(InsuranceReceivable::WORKFLOW_STATUS_RETURNED_TO_BRANCH_MAKER),
            'action' => 'Review',
        ];
    }
}
