<?php

namespace App\Models;

use App\Data\ClaimDocuments\ClaimDocumentChecklistItem;
use App\Jobs\RunKolekRpaJob;
use Database\Factories\InsuranceReceivableFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

#[Fillable([
    'origin_type',
    'branch_office_id',
    'branch_code',
    'cif_no',
    'cif_no_alt',
    'loan_account_number',
    'alt_number',
    'customer_name',
    'date_of_death',
    'death_document_condition',
    'insurance_company_id',
    'claim_status_id',
    'credit_limit',
    'loan_outstanding',
    'contract_outstanding_amount',
    'contract_outstanding_requested_as_of',
    'contract_outstanding_as_of',
    'contract_outstanding_product_code',
    'contract_outstanding_trx_type',
    'contract_outstanding_api_log_id',
    'collectability',
    'original_collectability',
    'original_collectability_bpr',
    'original_collectability_mode',
    'original_collectability_mode_bpr',
    'dpd',
    'product_id',
    'product_name',
    'saving_account_for_loan_repayment',
    'original_saving_account_for_loan_repayment',
    'start_period',
    'end_period',
    'receivable_formation_date',
    'receivable_amount',
    'remaining_receivable_amount',
    'workflow_status',
    'system_status',
    'last_error_message',
    'stage',
    'created_by',
    'submitted_at',
    'documents_completed_at',
    'documents_expired_at',
    'approved_at',
    'inquiry_completed_at',
    'early_termination_executed_at',
    'early_termination_resolved_at',
    'policy_number',
    'claim_number',
    'registered_at',
    'sent_to_insurer_at',
    'claim_lifecycle_status',
])]
class InsuranceReceivable extends Model
{
    /** @use HasFactory<InsuranceReceivableFactory> */
    use HasFactory, SoftDeletes;

    public const ORIGIN_TYPE_LEGACY = 'legacy';

    public const ORIGIN_TYPE_WORKFLOW = 'workflow';

    public const EVENT_ACCOUNTING_FOLLOW_UP_OPENED = 'accounting_follow_up_opened';

    public const EVENT_ACCOUNTING_FOLLOW_UP_CLOSED = 'accounting_follow_up_closed';

    public const WORKFLOW_STATUS_DRAFT = 'draft';

    public const WORKFLOW_STATUS_SUBMITTED = 'submitted';

    public const WORKFLOW_STATUS_COLLECTABILITY_CONFIRMATION_PENDING = 'collectability_confirmation_pending';

    public const WORKFLOW_STATUS_RETURNED_TO_BRANCH_MAKER = 'returned_to_branch_maker';

    public const WORKFLOW_STATUS_REJECTED = 'rejected';

    public const WORKFLOW_STATUS_CANCELLED = 'cancelled';

    public const WORKFLOW_STATUS_ACCOUNTING_VALIDATION = 'accounting_validation';

    public const WORKFLOW_STATUS_RECEIVABLE_FORMED = 'receivable_formed';

    public const WORKFLOW_STATUS_MANUAL_EARLY_TERMINATION_PENDING = 'manual_early_termination_pending';

    public const WORKFLOW_STATUS_MANUAL_EARLY_TERMINATION_SUBMITTED = 'manual_early_termination_submitted';

    public const WORKFLOW_STATUS_EARLY_TERMINATION_EXECUTED = 'early_termination_executed';

    public const WORKFLOW_STATUS_EARLY_TERMINATION_RESOLVED = 'early_termination_resolved';

    public const CLAIM_LIFECYCLE_DRAFT = 'draft';

    public const CLAIM_LIFECYCLE_SUBMITTED = 'submitted';

    public const CLAIM_LIFECYCLE_VERIFIKASI_INTERNAL = 'verifikasi_internal';

    public const CLAIM_LIFECYCLE_DOKUMEN_BELUM_LENGKAP = 'dokumen_belum_lengkap';

    public const CLAIM_LIFECYCLE_DOKUMEN_LENGKAP = 'dokumen_lengkap';

    public const CLAIM_LIFECYCLE_TERDAFTAR = 'terdaftar';

    public const CLAIM_LIFECYCLE_DALAM_PROSES_ASURANSI = 'dalam_proses_asuransi';

    public const CLAIM_LIFECYCLE_DISETUJUI = 'disetujui';

    public const CLAIM_LIFECYCLE_DITOLAK = 'ditolak';

    public const CLAIM_LIFECYCLE_PROSES_EX_GRATIA = 'proses_ex_gratia';

    public const CLAIM_LIFECYCLE_SELESAI = 'selesai';

    public const CLAIM_LIFECYCLE_DIBATALKAN = 'dibatalkan';

    public const CLOSED_CLAIM_LIFECYCLE_STATUSES = [self::CLAIM_LIFECYCLE_SELESAI, self::CLAIM_LIFECYCLE_DIBATALKAN];

    public const RECEIVABLE_STATUS_BELUM_TERBENTUK = 'belum_terbentuk';

    public const RECEIVABLE_STATUS_OUTSTANDING = 'outstanding';

    public const RECEIVABLE_STATUS_DIBAYAR_SEBAGIAN = 'dibayar_sebagian';

    public const RECEIVABLE_STATUS_LUNAS = 'lunas';

    /** Calendar days before the document expiry date at which a claim shows as Mendekati (monitoring report). */
    public const DOCUMENT_EXPIRY_WARNING_DAYS = 7;

    public const PAYMENT_TAT_WITHIN = 'dalam_tat';

    public const PAYMENT_TAT_WARNING = 'mendekati_tat';

    public const PAYMENT_TAT_OVERDUE = 'lewat_tat';

    public const PAYMENT_TAT_NOT_CONFIGURED = 'tidak_ada_konfigurasi';

    public const SYSTEM_STATUS_INQUIRY_QUEUED = 'inquiry_queued';

    public const SYSTEM_STATUS_INQUIRY_PROCESSING = 'inquiry_processing';

    public const SYSTEM_STATUS_INQUIRY_COMPLETED = 'inquiry_completed';

    public const SYSTEM_STATUS_INQUIRY_FAILED = 'inquiry_failed';

    public const SYSTEM_STATUS_REINQUIRY_REQUIRED = 'reinquiry_required';

    public const SYSTEM_STATUS_BRANCH_VALIDATION_FAILED = 'branch_validation_failed';

    public const SYSTEM_STATUS_EARLY_TERMINATION_QUEUED = 'early_termination_queued';

    public const SYSTEM_STATUS_EARLY_TERMINATION_PENDING = 'early_termination_pending';

    public const SYSTEM_STATUS_EARLY_TERMINATION_MANUAL_EXECUTION_REQUIRED = 'early_termination_manual_execution_required';

    public const SYSTEM_STATUS_EARLY_TERMINATION_TOP_UP_FAILED = 'early_termination_top_up_failed';

    public const SYSTEM_STATUS_EARLY_TERMINATION_TOP_UP_EXECUTED = 'early_termination_top_up_executed';

    public const SYSTEM_STATUS_EARLY_TERMINATION_PROCESSING = 'early_termination_processing';

    public const SYSTEM_STATUS_EARLY_TERMINATION_EXECUTED = 'early_termination_executed';

    public const SYSTEM_STATUS_EARLY_TERMINATION_FAILED = 'early_termination_failed';

    public const SYSTEM_STATUS_EARLY_TERMINATION_RESOLVED = 'early_termination_resolved';

    public const SYSTEM_STATUS_LEGACY_IMPORTED = 'legacy_imported';

    public const DOCUMENT_DISK = 'local';

    public const DEATH_DOCUMENT_CONDITION_HOSPITAL = 'hospital';

    public const DEATH_DOCUMENT_CONDITION_ACCIDENT = 'accident';

    public const DEATH_DOCUMENT_CONDITION_OVERSEAS = 'overseas';

    public const DEATH_DOCUMENT_CONDITION_HOME = 'home';

    public const DEATH_DOCUMENT_CONDITION_CIVIL_REGISTRY = 'civil_registry';

    /**
     * @return array<string, string>
     */
    public static function deathDocumentConditionOptions(): array
    {
        return [
            self::DEATH_DOCUMENT_CONDITION_HOSPITAL => 'Meninggal di rumah sakit',
            self::DEATH_DOCUMENT_CONDITION_ACCIDENT => 'Meninggal karena kecelakaan',
            self::DEATH_DOCUMENT_CONDITION_OVERSEAS => 'Meninggal di luar negeri',
            self::DEATH_DOCUMENT_CONDITION_HOME => 'Meninggal di rumah',
            self::DEATH_DOCUMENT_CONDITION_CIVIL_REGISTRY => 'Akta kematian Dukcapil',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function workflowStatusOptions(): array
    {
        return [
            self::WORKFLOW_STATUS_DRAFT => 'Draft',
            self::WORKFLOW_STATUS_SUBMITTED => 'Submitted',
            self::WORKFLOW_STATUS_COLLECTABILITY_CONFIRMATION_PENDING => 'Collectability confirmation pending',
            self::WORKFLOW_STATUS_RETURNED_TO_BRANCH_MAKER => 'Returned to branch maker',
            self::WORKFLOW_STATUS_REJECTED => 'Rejected',
            self::WORKFLOW_STATUS_CANCELLED => 'Cancelled',
            self::WORKFLOW_STATUS_ACCOUNTING_VALIDATION => 'Accounting validation',
            self::WORKFLOW_STATUS_RECEIVABLE_FORMED => 'Receivable formed',
            self::WORKFLOW_STATUS_MANUAL_EARLY_TERMINATION_PENDING => 'Manual Early Termination Pending',
            self::WORKFLOW_STATUS_MANUAL_EARLY_TERMINATION_SUBMITTED => 'Manual Early Termination Submitted',
            self::WORKFLOW_STATUS_EARLY_TERMINATION_EXECUTED => 'Early termination executed',
            self::WORKFLOW_STATUS_EARLY_TERMINATION_RESOLVED => 'Early termination resolved',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function originTypeOptions(): array
    {
        return [
            self::ORIGIN_TYPE_LEGACY => 'Legacy',
            self::ORIGIN_TYPE_WORKFLOW => 'Workflow',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function systemStatusOptions(): array
    {
        return [
            self::SYSTEM_STATUS_INQUIRY_QUEUED => 'Inquiry queued',
            self::SYSTEM_STATUS_INQUIRY_PROCESSING => 'Inquiry processing',
            self::SYSTEM_STATUS_INQUIRY_COMPLETED => 'Inquiry completed',
            self::SYSTEM_STATUS_INQUIRY_FAILED => 'Inquiry failed',
            self::SYSTEM_STATUS_REINQUIRY_REQUIRED => 'Re-inquiry required',
            self::SYSTEM_STATUS_BRANCH_VALIDATION_FAILED => 'Branch validation failed',
            self::SYSTEM_STATUS_EARLY_TERMINATION_QUEUED => 'Early termination queued',
            self::SYSTEM_STATUS_EARLY_TERMINATION_PENDING => 'Early termination pending',
            self::SYSTEM_STATUS_EARLY_TERMINATION_MANUAL_EXECUTION_REQUIRED => 'Manual Early Termination Required',
            self::SYSTEM_STATUS_EARLY_TERMINATION_TOP_UP_FAILED => 'Early termination top up failed',
            self::SYSTEM_STATUS_EARLY_TERMINATION_TOP_UP_EXECUTED => 'Early termination top up executed',
            self::SYSTEM_STATUS_EARLY_TERMINATION_PROCESSING => 'Early termination processing',
            self::SYSTEM_STATUS_EARLY_TERMINATION_EXECUTED => 'Early termination executed',
            self::SYSTEM_STATUS_EARLY_TERMINATION_FAILED => 'Early termination failed',
            self::SYSTEM_STATUS_EARLY_TERMINATION_RESOLVED => 'Early termination resolved',
            self::SYSTEM_STATUS_LEGACY_IMPORTED => 'Legacy imported',
        ];
    }

    public function isLegacyOrigin(): bool
    {
        return $this->origin_type === self::ORIGIN_TYPE_LEGACY;
    }

    public function isWorkflowOrigin(): bool
    {
        return $this->origin_type === null || $this->origin_type === self::ORIGIN_TYPE_WORKFLOW;
    }

    public function originLabel(): string
    {
        return self::originTypeOptions()[$this->origin_type] ?? (string) $this->origin_type;
    }

    /**
     * The workflow status a receivable holds while the given approval workflow waits on it.
     */
    public static function approvalWorkflowStatus(string $workflowCode): ?string
    {
        return match ($workflowCode) {
            ApprovalRequest::WORKFLOW_CLAIM_SUBMISSION_BRANCH => self::WORKFLOW_STATUS_SUBMITTED,
            ApprovalRequest::WORKFLOW_IT_RECEIVABLE_FORMATION => self::WORKFLOW_STATUS_COLLECTABILITY_CONFIRMATION_PENDING,
            ApprovalRequest::WORKFLOW_ACCOUNTING_RECEIVABLE_VALIDATION => self::WORKFLOW_STATUS_ACCOUNTING_VALIDATION,
            default => null,
        };
    }

    public function isTerminal(): bool
    {
        return in_array($this->workflow_status, [
            self::WORKFLOW_STATUS_REJECTED,
            self::WORKFLOW_STATUS_CANCELLED,
        ], true);
    }

    /** Claim status only means something once the receivable is formed, and a request must actually change it. */
    public function isFormed(): bool
    {
        return in_array($this->workflow_status, [
            self::WORKFLOW_STATUS_RECEIVABLE_FORMED,
            self::WORKFLOW_STATUS_MANUAL_EARLY_TERMINATION_PENDING,
            self::WORKFLOW_STATUS_MANUAL_EARLY_TERMINATION_SUBMITTED,
            self::WORKFLOW_STATUS_EARLY_TERMINATION_EXECUTED,
            self::WORKFLOW_STATUS_EARLY_TERMINATION_RESOLVED,
        ], true);
    }

    public function assertClaimStatusChangeable(mixed $toClaimStatusId): void
    {
        $this->assertClaimStatusOpen();

        if (! $this->isFormed()) {
            throw ValidationException::withMessages([
                'insurance_receivable_id' => 'Claim status can only be updated after the receivable is formed.',
            ]);
        }

        if ((int) $toClaimStatusId === (int) $this->claim_status_id) {
            throw ValidationException::withMessages([
                'to_claim_status_id' => 'Target claim status is the same as the current claim status.',
            ]);
        }
    }

    /** Selesai or Dibatalkan (or an internally ended workflow): the claim status is final. */
    public function isClaimStatusLocked(): bool
    {
        return $this->isTerminal() || $this->isClaimClosed();
    }

    public function assertClaimStatusOpen(): void
    {
        if ($this->isClaimStatusLocked()) {
            throw ValidationException::withMessages([
                'insurance_receivable_id' => 'The claim is finished; its claim status can no longer be updated.',
            ]);
        }
    }

    public function isEditable(): bool
    {
        return $this->isWorkflowOrigin()
            && in_array($this->workflow_status, [
                self::WORKFLOW_STATUS_DRAFT,
                self::WORKFLOW_STATUS_RETURNED_TO_BRANCH_MAKER,
            ], true) && ! $this->isTerminal();
    }

    /**
     * Claim documents: free to upload or replace (unless accepted) while the branch maker owns the draft. After
     * submission KC may still add missing documents and re-upload rejected ones, even after the cover letter
     * (Manual Book 4.3/4.5), until the documents are declared complete. Terminal: locked.
     */
    public function allowsClaimDocumentUpload(string $checklistStatus): bool
    {
        if ($this->isEditable()) {
            return in_array($checklistStatus, [
                ClaimDocumentChecklistItem::STATUS_MISSING,
                ClaimDocumentChecklistItem::STATUS_UPLOADED,
                ClaimDocumentChecklistItem::STATUS_REJECTED,
            ], true);
        }

        return $this->isWorkflowOrigin()
            && ! $this->isTerminal()
            && $this->documents_completed_at === null
            && in_array($checklistStatus, [
                ClaimDocumentChecklistItem::STATUS_MISSING,
                ClaimDocumentChecklistItem::STATUS_REJECTED,
            ], true);
    }

    public function documentExpiryDate(): ?Carbon
    {
        return $this->submitted_at === null ? null : $this->insuranceCompany?->documentExpiryDate($this->submitted_at);
    }

    public function receivesDocumentReminders(): bool
    {
        return $this->submitted_at !== null
            && $this->documents_completed_at === null
            && $this->documents_expired_at === null
            && $this->isWorkflowOrigin()
            && ! $this->isTerminal()
            && ! $this->isClaimClosed()
            && $this->insuranceCompany?->hasReminderConfig() === true;
    }

    /** Selesai or Dibatalkan: the claim needs no more documents, reminders or expiry notices. */
    public function isClaimClosed(): bool
    {
        return in_array($this->claim_lifecycle_status, self::CLOSED_CLAIM_LIFECYCLE_STATUSES, true);
    }

    /**
     * Reminders fall on calendar day interval, 2x interval, ... up to the insurer's last reminder day, counted from
     * submitted_at. Returns the latest such day already reached and not yet sent, so a missed run catches up once.
     */
    public function dueDocumentReminderDay(): ?int
    {
        if (! $this->receivesDocumentReminders()) {
            return null;
        }

        $interval = $this->insuranceCompany->reminder_interval_days;
        $elapsed = (int) $this->submitted_at->copy()->startOfDay()->diffInDays(today());
        $latest = min(intdiv($elapsed, $interval), intdiv($this->insuranceCompany->reminder_last_day, $interval)) * $interval;

        $sentDay = array_key_exists('document_reminders_max_reminder_day', $this->attributes)
            ? $this->attributes['document_reminders_max_reminder_day']
            : $this->documentReminders()->max('reminder_day');

        return $latest >= $interval && $latest > (int) $sentDay ? $latest : null;
    }

    public function nextDocumentReminderDate(): ?Carbon
    {
        if (! $this->receivesDocumentReminders()) {
            return null;
        }

        if ($this->dueDocumentReminderDay() !== null) {
            return today();
        }

        $interval = $this->insuranceCompany->reminder_interval_days;
        $elapsed = (int) $this->submitted_at->copy()->startOfDay()->diffInDays(today());
        $next = (intdiv($elapsed, $interval) + 1) * $interval;

        return $next > $this->insuranceCompany->reminder_last_day ? null : $this->submitted_at->copy()->startOfDay()->addDays($next);
    }

    public function documentStatusLabel(): string
    {
        return match (true) {
            $this->documents_completed_at !== null => 'Lengkap',
            $this->documents_expired_at !== null => 'Kedaluwarsa',
            $this->approvalRequests()
                ->where('workflow_code', ApprovalRequest::WORKFLOW_DOCUMENT_COMPLETENESS)
                ->where('status', ApprovalRequest::STATUS_SUBMITTED)
                ->exists() => 'Menunggu Approval Lengkap',
            default => 'Belum Lengkap',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function claimLifecycleStatusOptions(): array
    {
        return [
            self::CLAIM_LIFECYCLE_DRAFT => 'Draft',
            self::CLAIM_LIFECYCLE_SUBMITTED => 'Submitted',
            self::CLAIM_LIFECYCLE_VERIFIKASI_INTERNAL => 'Verifikasi Internal',
            self::CLAIM_LIFECYCLE_DOKUMEN_BELUM_LENGKAP => 'Dokumen Belum Lengkap',
            self::CLAIM_LIFECYCLE_DOKUMEN_LENGKAP => 'Dokumen Lengkap',
            self::CLAIM_LIFECYCLE_TERDAFTAR => 'Terdaftar',
            self::CLAIM_LIFECYCLE_DALAM_PROSES_ASURANSI => 'Dalam Proses Asuransi',
            self::CLAIM_LIFECYCLE_DISETUJUI => 'Disetujui',
            self::CLAIM_LIFECYCLE_DITOLAK => 'Ditolak',
            self::CLAIM_LIFECYCLE_PROSES_EX_GRATIA => 'Proses Ex-Gratia',
            self::CLAIM_LIFECYCLE_SELESAI => 'Selesai',
            self::CLAIM_LIFECYCLE_DIBATALKAN => 'Dibatalkan/Ditolak Internal',
        ];
    }

    public function claimBranchCode(): string
    {
        return (string) ($this->branch_code ?: $this->branchOffice?->branch_code);
    }

    /**
     * KLM/{branch code}/{YYYY}/{seq}: the sequence runs per branch per year. Callers serialize on the branch row.
     */
    public static function nextClaimNumber(string $branchCode, int $year): string
    {
        $prefix = "KLM/{$branchCode}/{$year}/";
        $last = self::withTrashed()
            ->where('claim_number', 'like', $prefix.'%')
            ->pluck('claim_number')
            ->map(fn (string $number): int => (int) substr($number, strlen($prefix)))
            ->max() ?? 0;

        return $prefix.str_pad((string) ($last + 1), 4, '0', STR_PAD_LEFT);
    }

    public function claimLifecycleStatusLabel(): string
    {
        return self::claimLifecycleStatusOptions()[$this->claim_lifecycle_status] ?? (string) $this->claim_lifecycle_status;
    }

    /**
     * Status Klaim (Manual Book 6.1), first match wins. The one place that maps workflow events to it.
     */
    public function resolveClaimLifecycleStatus(): string
    {
        $followUp = $this->claimFollowUps()
            ->whereIn('status', [ClaimFollowUp::STATUS_APPROVED, ClaimFollowUp::STATUS_COMPLETED])
            ->latest('id')
            ->first();
        $claimCode = ClaimStatus::query()->whereKey($this->claim_status_id)->value('code');

        return match (true) {
            // Internal rejection or cancel is not an insurer outcome; the manual's list has no value for it.
            $this->isTerminal() => self::CLAIM_LIFECYCLE_DIBATALKAN,
            $followUp?->decision === ClaimFollowUp::DECISION_NOT_CONTINUED,
            $followUp?->status === ClaimFollowUp::STATUS_COMPLETED,
            // Manual Book 6.1: any paid-off receivable is done, whatever the insurer decided (e.g. Ditolak paid by heirs).
            $this->receivableStatus() === self::RECEIVABLE_STATUS_LUNAS => self::CLAIM_LIFECYCLE_SELESAI,
            $followUp !== null => self::CLAIM_LIFECYCLE_PROSES_EX_GRATIA,
            $claimCode === ClaimStatus::REJECTED_CODE => self::CLAIM_LIFECYCLE_DITOLAK,
            $claimCode === ClaimStatus::APPROVED_CODE => self::CLAIM_LIFECYCLE_DISETUJUI,
            $this->sent_to_insurer_at !== null,
            // Legacy claims were filed with the insurer before import; registration and document rules do not apply.
            $this->isLegacyOrigin() => self::CLAIM_LIFECYCLE_DALAM_PROSES_ASURANSI,
            filled($this->claim_number) => self::CLAIM_LIFECYCLE_TERDAFTAR,
            in_array($this->workflow_status, [self::WORKFLOW_STATUS_DRAFT, self::WORKFLOW_STATUS_RETURNED_TO_BRANCH_MAKER], true) => self::CLAIM_LIFECYCLE_DRAFT,
            $this->workflow_status === self::WORKFLOW_STATUS_SUBMITTED => $this->branchApproverStepDone()
                ? self::CLAIM_LIFECYCLE_VERIFIKASI_INTERNAL
                : self::CLAIM_LIFECYCLE_SUBMITTED,
            $this->documents_completed_at !== null => self::CLAIM_LIFECYCLE_DOKUMEN_LENGKAP,
            default => self::CLAIM_LIFECYCLE_DOKUMEN_BELUM_LENGKAP,
        };
    }

    public function refreshClaimLifecycleStatus(): void
    {
        $status = $this->resolveClaimLifecycleStatus();

        if ($status !== $this->claim_lifecycle_status) {
            $this->forceFill(['claim_lifecycle_status' => $status])->saveQuietly();
        }
    }

    private function branchApproverStepDone(): bool
    {
        return $this->approvalRequests()
            ->where('workflow_code', ApprovalRequest::WORKFLOW_CLAIM_SUBMISSION_BRANCH)
            ->where('status', ApprovalRequest::STATUS_SUBMITTED)
            ->whereHas('steps', fn (Builder $query) => $query
                ->where('role_name', 'branch_approver')
                ->where('status', ApprovalStep::STATUS_APPROVED))
            ->exists();
    }

    /**
     * @return array<string, string>
     */
    public static function receivableStatusOptions(): array
    {
        return [
            self::RECEIVABLE_STATUS_BELUM_TERBENTUK => 'Belum Terbentuk',
            self::RECEIVABLE_STATUS_OUTSTANDING => 'Outstanding',
            self::RECEIVABLE_STATUS_DIBAYAR_SEBAGIAN => 'Dibayar Sebagian',
            self::RECEIVABLE_STATUS_LUNAS => 'Lunas',
        ];
    }

    /**
     * Status Piutang (Manual Book 6.2), derived from formation and the remaining balance.
     */
    public function receivableStatus(): string
    {
        // The inquiry fills receivable_amount early; only formation (or legacy import) makes it a receivable.
        if ($this->receivable_amount === null || (! $this->isLegacyOrigin() && $this->receivable_formation_date === null)) {
            return self::RECEIVABLE_STATUS_BELUM_TERBENTUK;
        }

        $remaining = (float) $this->remaining_receivable_amount;

        return match (true) {
            $remaining <= 0 => self::RECEIVABLE_STATUS_LUNAS,
            $remaining < (float) $this->receivable_amount => self::RECEIVABLE_STATUS_DIBAYAR_SEBAGIAN,
            default => self::RECEIVABLE_STATUS_OUTSTANDING,
        };
    }

    public function scopeReceivableStatus(Builder $query, string $status): void
    {
        $formed = fn (Builder $query): Builder => $query->formedReceivable();

        match ($status) {
            self::RECEIVABLE_STATUS_BELUM_TERBENTUK => $query->whereNot($formed),
            self::RECEIVABLE_STATUS_LUNAS => $query->where($formed)->where('remaining_receivable_amount', '<=', 0),
            self::RECEIVABLE_STATUS_DIBAYAR_SEBAGIAN => $query->where($formed)
                ->where('remaining_receivable_amount', '>', 0)
                ->whereColumn('remaining_receivable_amount', '<', 'receivable_amount'),
            self::RECEIVABLE_STATUS_OUTSTANDING => $query->where($formed)
                ->where('remaining_receivable_amount', '>', 0)
                ->whereColumn('remaining_receivable_amount', '>=', 'receivable_amount'),
            default => null,
        };
    }

    /** Receivables that exist as receivables (Status Piutang is not Belum Terbentuk). */
    public function scopeFormedReceivable(Builder $query): void
    {
        $query->whereNotNull('receivable_amount')
            ->where(fn (Builder $query) => $query->where('origin_type', self::ORIGIN_TYPE_LEGACY)->orWhereNotNull('receivable_formation_date'));
    }

    /** Submitted workflow claims whose documents are neither complete nor (yet) handled as final. */
    public function scopeDocumentsOutstanding(Builder $query): void
    {
        $query->where('origin_type', self::ORIGIN_TYPE_WORKFLOW)
            ->whereNotNull('submitted_at')
            ->whereNotIn('workflow_status', [self::WORKFLOW_STATUS_REJECTED, self::WORKFLOW_STATUS_CANCELLED])
            ->whereNotIn('claim_lifecycle_status', self::CLOSED_CLAIM_LIFECYCLE_STATUSES)
            ->whereNull('documents_completed_at');
    }

    /**
     * Adds latest_decision_date / latest_decision_reason in SQL, so lists need no query per row.
     */
    public function scopeWithLatestDecision(Builder $query): void
    {
        $latest = fn (string $column) => ClaimStatusChangeRequest::query()
            ->selectRaw($column)
            ->whereColumn('insurance_receivable_id', 'insurance_receivables.id')
            ->whereColumn('to_claim_status_id', 'insurance_receivables.claim_status_id')
            ->where('status', ClaimStatusChangeRequest::STATUS_APPROVED)
            ->orderByDesc('approved_at')
            ->orderByDesc('id')
            ->limit(1);

        if ($query->getQuery()->columns === null) {
            $query->select('insurance_receivables.*');
        }

        $query->addSelect([
            'latest_decision_date' => $latest('COALESCE(decision_date, DATE(approved_at))'),
            'latest_decision_reason' => $latest('reason'),
        ]);
    }

    /**
     * Ids of claims with outstanding documents whose expiry date has passed or is at most N days away.
     * ponytail: working-day expiry does not translate to SQL, so candidates are checked in PHP; store the expiry date if the set grows large.
     *
     * @return list<int>
     */
    public static function documentExpiryNearOrPastIds(): array
    {
        $limit = today()->addDays(self::DOCUMENT_EXPIRY_WARNING_DAYS);

        return self::query()
            ->documentsOutstanding()
            ->with('insuranceCompany')
            ->get()
            ->filter(fn (self $receivable): bool => $receivable->documents_expired_at !== null
                || ($receivable->documentExpiryDate()?->lte($limit) ?? false))
            ->pluck('id')
            ->values()
            ->all();
    }

    public function documentsExpiredOrPastExpiry(): bool
    {
        return $this->documents_expired_at !== null || ($this->documentExpiryDate()?->lt(today()) ?? false);
    }

    /** Whole months since formation, the same count CKPN uses for its age buckets. */
    public function receivableAgeMonths(): ?int
    {
        return $this->receivable_formation_date === null
            ? null
            : (int) floor($this->receivable_formation_date->copy()->startOfDay()->diffInMonths(today()));
    }

    /**
     * Tanggal keputusan asuransi of the approval now in force: the latest approved change to this claim status.
     */
    public function latestDecisionDate(): ?Carbon
    {
        if (array_key_exists('latest_decision_date', $this->attributes)) {
            return $this->attributes['latest_decision_date'] === null ? null : Carbon::parse($this->attributes['latest_decision_date'])->startOfDay();
        }

        $request = $this->claimStatusChangeRequests()
            ->where('status', ClaimStatusChangeRequest::STATUS_APPROVED)
            ->where('to_claim_status_id', $this->claim_status_id)
            ->latest('approved_at')
            ->latest('id')
            ->first();

        return $request?->decision_date ?? $request?->approved_at;
    }

    /**
     * Payment TAT (Manual Book 4.6): an approved, unpaid claim counted from the insurer decision date in the
     * insurer's unit. Null when it does not apply.
     *
     * @return array{status: string, due_date: ?Carbon, warning_date: ?Carbon, decision_date: Carbon}|null
     */
    public function paymentTat(): ?array
    {
        $claimCode = $this->relationLoaded('claimStatus') && $this->claimStatus?->id === (int) $this->claim_status_id
            ? $this->claimStatus->code
            : ClaimStatus::query()->whereKey($this->claim_status_id)->value('code');

        if ($claimCode !== ClaimStatus::APPROVED_CODE
            || (float) $this->remaining_receivable_amount <= 0) {
            return null;
        }

        $decisionDate = $this->latestDecisionDate();

        if (! $decisionDate instanceof Carbon) {
            return null;
        }

        $company = $this->insuranceCompany;

        if (! $company?->payment_tat_value || blank($company->payment_tat_unit)) {
            return ['status' => self::PAYMENT_TAT_NOT_CONFIGURED, 'due_date' => null, 'warning_date' => null, 'decision_date' => $decisionDate];
        }

        $due = InsuranceCompany::addDays($decisionDate, $company->payment_tat_value, $company->payment_tat_unit);
        $warning = $company->payment_tat_warning_value
            ? InsuranceCompany::addDays($decisionDate, $company->payment_tat_warning_value, $company->payment_tat_unit)
            : null;

        $status = match (true) {
            today()->gt($due) => self::PAYMENT_TAT_OVERDUE,
            $warning !== null && today()->gte($warning) => self::PAYMENT_TAT_WARNING,
            default => self::PAYMENT_TAT_WITHIN,
        };

        return ['status' => $status, 'due_date' => $due, 'warning_date' => $warning, 'decision_date' => $decisionDate];
    }

    /**
     * @return array<string, string>
     */
    public static function paymentTatStatusOptions(): array
    {
        return [
            self::PAYMENT_TAT_WITHIN => 'Dalam TAT',
            self::PAYMENT_TAT_WARNING => 'Mendekati TAT',
            self::PAYMENT_TAT_OVERDUE => 'Lewat TAT',
            self::PAYMENT_TAT_NOT_CONFIGURED => 'Tidak ada konfigurasi',
        ];
    }

    /**
     * Working-day due dates do not translate to SQL, so the candidates (approved, unpaid) are checked in PHP.
     * ponytail: loads every approved unpaid claim; store a due date if that set grows large.
     *
     * @return list<int>
     */
    public static function paymentTatOverdueIds(): array
    {
        return self::query()
            ->with('insuranceCompany')
            ->whereHas('claimStatus', fn (Builder $query) => $query->where('code', ClaimStatus::APPROVED_CODE))
            ->where('remaining_receivable_amount', '>', 0)
            ->get()
            ->filter(fn (self $receivable): bool => ($receivable->paymentTat()['status'] ?? null) === self::PAYMENT_TAT_OVERDUE)
            ->pluck('id')
            ->values()
            ->all();
    }

    /**
     * Debtor's own (AGF) saving account: after the OPER RPA the live repayment account is branch OPER.
     */
    public function debtorSavingAccount(): string
    {
        $original = trim((string) $this->original_saving_account_for_loan_repayment);

        if ($original !== '') {
            return $original;
        }

        // A loan still on the branch OPER account (e.g. a rejected earlier receivable not yet restored) has no known debtor account.
        $current = trim((string) $this->saving_account_for_loan_repayment);

        return strtoupper($current) === strtoupper(trim((string) $this->branch_code)).'000OPER' ? '' : $current;
    }

    /**
     * The debtor account an earlier receivable of the same loan saved before its OPER switch.
     */
    public function earlierOriginalSavingAccount(): ?string
    {
        return self::query()
            ->where('loan_account_number', $this->loan_account_number)
            ->whereKeyNot($this->getKey())
            ->whereNotNull('original_saving_account_for_loan_repayment')
            ->latest('id')
            ->value('original_saving_account_for_loan_repayment');
    }

    /**
     * BI and BPR kolek change type to restore. A side saved without its mode goes back to Automatic, Fincloud's default.
     *
     * @return array{string, string}
     */
    public function originalCollectabilityModes(): array
    {
        return [
            filled($this->original_collectability_mode) ? $this->original_collectability_mode : 'Automatic',
            filled($this->original_collectability_mode_bpr) ? $this->original_collectability_mode_bpr : 'Automatic',
        ];
    }

    /**
     * The earlier receivable of the same loan that saved its BI and BPR collectability before its kolek 5 RPA.
     */
    public function earlierOriginalCollectability(): ?self
    {
        return self::query()
            ->where('loan_account_number', $this->loan_account_number)
            ->whereKeyNot($this->getKey())
            ->whereNotNull('original_collectability')
            ->latest('id')
            ->first(['id', 'original_collectability', 'original_collectability_bpr', 'original_collectability_mode', 'original_collectability_mode_bpr']);
    }

    /**
     * The OPER RPA remembers the pre-OPER account for this loan, so the loan number is fixed once it ran.
     */
    public function hasOperRpaRun(): bool
    {
        $operation = RunKolekRpaJob::OPERATION_OPER_ACCOUNT;

        return filled($this->original_saving_account_for_loan_repayment)
            || $this->stageLogs()->whereIn('event', ["{$operation}_rpa_succeeded", "{$operation}_rpa_failed"])->exists();
    }

    public function canRetryInquiry(): bool
    {
        return $this->isWorkflowOrigin()
            && ! $this->isTerminal()
            && in_array($this->workflow_status, [
                self::WORKFLOW_STATUS_DRAFT,
                self::WORKFLOW_STATUS_RETURNED_TO_BRANCH_MAKER,
            ], true)
            && (in_array($this->system_status, [
                self::SYSTEM_STATUS_INQUIRY_FAILED,
                self::SYSTEM_STATUS_REINQUIRY_REQUIRED,
            ], true)
                // D6: inquiry completed but the automatic submission failed, so nothing is waiting for approval.
                || ($this->system_status === self::SYSTEM_STATUS_INQUIRY_COMPLETED
                    && ! $this->approvalRequests()
                        ->where('workflow_code', '!=', ApprovalRequest::WORKFLOW_DOCUMENT_COMPLETENESS)
                        ->where('status', ApprovalRequest::STATUS_SUBMITTED)
                        ->exists()));
    }

    public function canCancelFailedInquiry(): bool
    {
        return $this->isWorkflowOrigin()
            && ! $this->isTerminal()
            && in_array($this->workflow_status, [
                self::WORKFLOW_STATUS_DRAFT,
                self::WORKFLOW_STATUS_RETURNED_TO_BRANCH_MAKER,
            ], true)
            && in_array($this->system_status, [
                self::SYSTEM_STATUS_INQUIRY_FAILED,
                self::SYSTEM_STATUS_REINQUIRY_REQUIRED,
            ], true);
    }

    public function canResolveEarlyTermination(): bool
    {
        if ($this->isLegacyOrigin()) {
            return false;
        }

        if ($this->isTerminal()) {
            return false;
        }

        if ($this->system_status === self::SYSTEM_STATUS_EARLY_TERMINATION_FAILED) {
            return true;
        }

        return $this->system_status === self::SYSTEM_STATUS_EARLY_TERMINATION_MANUAL_EXECUTION_REQUIRED
            && $this->workflow_status !== self::WORKFLOW_STATUS_MANUAL_EARLY_TERMINATION_PENDING;
    }

    /**
     * Rejected in Accounting Validation with money still to settle by hand (refunds, an installment posted from OPER).
     */
    public function scopeAccountingFollowUpOpen(Builder $query): void
    {
        $query->whereHas('stageLogs', fn (Builder $query) => $query->where('event', self::EVENT_ACCOUNTING_FOLLOW_UP_OPENED))
            ->whereDoesntHave('stageLogs', fn (Builder $query) => $query->where('event', self::EVENT_ACCOUNTING_FOLLOW_UP_CLOSED));
    }

    /**
     * Staf IT already verified kolek 5 and OPER; only the IT approver's step is left.
     */
    public function scopeAwaitingItApproval(Builder $query): void
    {
        $query->where('workflow_status', self::WORKFLOW_STATUS_COLLECTABILITY_CONFIRMATION_PENDING)
            ->whereHas('approvalRequests', fn (Builder $query) => $query
                ->where('workflow_code', ApprovalRequest::WORKFLOW_IT_RECEIVABLE_FORMATION)
                ->where('status', ApprovalRequest::STATUS_SUBMITTED)
                ->whereHas('steps', fn (Builder $query) => $query
                    ->where('role_name', 'it_maker')
                    ->where('status', ApprovalStep::STATUS_APPROVED)));
    }

    public function awaitsItApproval(): bool
    {
        return self::query()->whereKey($this->getKey())->awaitingItApproval()->exists();
    }

    public function hasOpenAccountingFollowUp(): bool
    {
        return self::query()->whereKey($this->getKey())->accountingFollowUpOpen()->exists();
    }

    /** Another receivable of the loan that is not rejected or cancelled: one loan, one live receivable. */
    public static function loanHasActiveReceivable(string $loanAccountNumber, ?int $exceptId = null): bool
    {
        return self::query()
            ->where('loan_account_number', trim($loanAccountNumber))
            ->when($exceptId !== null, fn (Builder $query) => $query->whereKeyNot($exceptId))
            ->whereNotIn('workflow_status', [self::WORKFLOW_STATUS_REJECTED, self::WORKFLOW_STATUS_CANCELLED])
            ->exists();
    }

    public static function loanHasOpenAccountingFollowUp(string $loanAccountNumber, ?int $exceptId = null): bool
    {
        return self::query()
            ->where('loan_account_number', trim($loanAccountNumber))
            ->when($exceptId !== null, fn (Builder $query) => $query->whereKeyNot($exceptId))
            ->accountingFollowUpOpen()
            ->exists();
    }

    /**
     * Another receivable of the loan has a Core posting whose outcome is not settled: a refund that may have paid a
     * journal, or a bank OPER installment whose journal is not known yet. Until it is resolved, this loan's post-death
     * payments cannot be classified safely (refunded twice, or the bank's own installment paid to the debtor).
     */
    public static function loanHasUnsettledCoreOutcome(string $loanAccountNumber, int $exceptId): bool
    {
        $loan = trim($loanAccountNumber);

        return InsuranceReceivableInstallmentRepayment::query()
            ->where('account_number', $loan)
            ->where('insurance_receivable_id', '!=', $exceptId)
            ->whereIn('status', [
                InsuranceReceivableInstallmentRepayment::STATUS_PROCESSING,
                InsuranceReceivableInstallmentRepayment::STATUS_UNKNOWN_TIMEOUT,
                InsuranceReceivableInstallmentRepayment::STATUS_RECONCILIATION_REQUIRED,
                InsuranceReceivableInstallmentRepayment::STATUS_VERIFICATION_FAILED_AFTER_EXECUTION,
            ])
            ->exists()
            || GlToGlTransaction::query()
                ->where('purpose', GlToGlTransaction::PURPOSE_POST_DEATH_AUTODEBIT_REFUND)
                ->where('insurance_receivable_id', '!=', $exceptId)
                ->whereHas('insuranceReceivable', fn (Builder $query) => $query->where('loan_account_number', $loan))
                ->get()
                ->contains(fn (GlToGlTransaction $refund): bool => ! $refund->isSatisfied() && ! $refund->canRetry());
    }

    public function canReconcileEarlyTerminationTopUp(): bool
    {
        if ($this->isLegacyOrigin() || $this->isTerminal()) {
            return false;
        }

        return $this->glToGlTransactions()
            ->whereIn('purpose', self::reconcilableGlPurposes())
            ->awaitingReconciliation()
            ->exists();
    }

    /**
     * @return list<string>
     */
    public static function reconcilableGlPurposes(): array
    {
        return [
            GlToGlTransaction::PURPOSE_EARLY_TERMINATION_FLAT_SPREAD_TOP_UP,
            GlToGlTransaction::PURPOSE_EARLY_TERMINATION_CONTRACT_TOP_UP,
            GlToGlTransaction::PURPOSE_POST_DEATH_AUTODEBIT_REFUND,
        ];
    }

    /**
     * Any post-death refund attempt not proven to have failed in Core (pending, unknown, posted) pins Accounting Validation.
     */
    public function postDeathRefundMayHavePosted(): bool
    {
        return $this->glToGlTransactions()
            ->where('purpose', GlToGlTransaction::PURPOSE_POST_DEATH_AUTODEBIT_REFUND)
            ->get()
            ->contains(fn (GlToGlTransaction $transaction): bool => ! $transaction->canRetry());
    }

    public function canRetryInstallmentRepayment(): bool
    {
        if ($this->isLegacyOrigin() || $this->isTerminal()) {
            return false;
        }

        $repayment = $this->installmentRepayment;

        return $repayment instanceof InsuranceReceivableInstallmentRepayment
            && $repayment->canRetry()
            && $this->workflow_status === self::WORKFLOW_STATUS_ACCOUNTING_VALIDATION;
    }

    public function canResolveInstallmentRepayment(): bool
    {
        if ($this->isLegacyOrigin() || $this->isTerminal()) {
            return false;
        }

        $repayment = $this->installmentRepayment;

        return $repayment instanceof InsuranceReceivableInstallmentRepayment
            && $repayment->canResolve()
            && $this->workflow_status === self::WORKFLOW_STATUS_ACCOUNTING_VALIDATION;
    }

    public function requiresManualEarlyTerminationExecution(): bool
    {
        return $this->isWorkflowOrigin()
            && $this->system_status === self::SYSTEM_STATUS_EARLY_TERMINATION_MANUAL_EXECUTION_REQUIRED;
    }

    public function canSubmitManualEarlyTerminationConfirmation(): bool
    {
        return $this->isWorkflowOrigin()
            && ! $this->isTerminal()
            && $this->workflow_status === self::WORKFLOW_STATUS_MANUAL_EARLY_TERMINATION_PENDING
            && $this->system_status === self::SYSTEM_STATUS_EARLY_TERMINATION_MANUAL_EXECUTION_REQUIRED;
    }

    public function manualEarlyTerminationSubmitted(): bool
    {
        return $this->isWorkflowOrigin()
            && ! $this->isTerminal()
            && $this->workflow_status === self::WORKFLOW_STATUS_MANUAL_EARLY_TERMINATION_SUBMITTED
            && $this->system_status === self::SYSTEM_STATUS_EARLY_TERMINATION_MANUAL_EXECUTION_REQUIRED;
    }

    /**
     * @return BelongsTo<BranchOffice, $this>
     */
    public function branchOffice(): BelongsTo
    {
        return $this->belongsTo(BranchOffice::class);
    }

    /**
     * @return BelongsTo<InsuranceCompany, $this>
     */
    public function insuranceCompany(): BelongsTo
    {
        return $this->belongsTo(InsuranceCompany::class);
    }

    /**
     * @return BelongsTo<ClaimStatus, $this>
     */
    public function claimStatus(): BelongsTo
    {
        return $this->belongsTo(ClaimStatus::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return HasMany<InsuranceReceivableDocument, $this>
     */
    public function documents(): HasMany
    {
        return $this->hasMany(InsuranceReceivableDocument::class);
    }

    /**
     * @return HasMany<InsuranceReceivableDocumentReminder, $this>
     */
    public function documentReminders(): HasMany
    {
        return $this->hasMany(InsuranceReceivableDocumentReminder::class);
    }

    /**
     * @return MorphMany<ApprovalRequest, $this>
     */
    public function approvalRequests(): MorphMany
    {
        return $this->morphMany(ApprovalRequest::class, 'approvable');
    }

    /**
     * @return HasMany<InsuranceReceivableFieldChangeLog, $this>
     */
    public function fieldChangeLogs(): HasMany
    {
        return $this->hasMany(InsuranceReceivableFieldChangeLog::class);
    }

    /**
     * @return HasOne<InsuranceReceivableInstallmentRepayment, $this>
     */
    public function installmentRepayment(): HasOne
    {
        return $this->hasOne(InsuranceReceivableInstallmentRepayment::class);
    }

    /**
     * @return HasMany<EarlyTerminationTransaction, $this>
     */
    public function earlyTerminationTransactions(): HasMany
    {
        return $this->hasMany(EarlyTerminationTransaction::class);
    }

    /**
     * @return HasMany<EarlyTerminationBalanceInquiry, $this>
     */
    public function earlyTerminationBalanceInquiries(): HasMany
    {
        return $this->hasMany(EarlyTerminationBalanceInquiry::class);
    }

    /**
     * @return HasOne<EarlyTerminationBalanceInquiry, $this>
     */
    public function latestEarlyTerminationBalanceInquiry(): HasOne
    {
        return $this->hasOne(EarlyTerminationBalanceInquiry::class)->latestOfMany();
    }

    /**
     * @return HasOne<EarlyTerminationBalanceInquiry, $this>
     */
    public function latestPreTopUpInquiry(): HasOne
    {
        return $this->hasOne(EarlyTerminationBalanceInquiry::class)
            ->ofMany(['id' => 'max'], fn ($query) => $query->where(
                'context',
                EarlyTerminationBalanceInquiry::CONTEXT_PRE_TOP_UP,
            ));
    }

    /**
     * @return HasOne<EarlyTerminationBalanceInquiry, $this>
     */
    public function latestRetryPreTopUpInquiry(): HasOne
    {
        return $this->hasOne(EarlyTerminationBalanceInquiry::class)
            ->ofMany(['id' => 'max'], fn ($query) => $query->where(
                'context',
                EarlyTerminationBalanceInquiry::CONTEXT_RETRY_PRE_TOP_UP,
            ));
    }

    /**
     * @return HasOne<EarlyTerminationBalanceInquiry, $this>
     */
    public function latestPostTopUpVerificationInquiry(): HasOne
    {
        return $this->hasOne(EarlyTerminationBalanceInquiry::class)
            ->ofMany(['id' => 'max'], fn ($query) => $query->where(
                'context',
                EarlyTerminationBalanceInquiry::CONTEXT_POST_TOP_UP_VERIFICATION,
            ));
    }

    /**
     * @return HasOne<EarlyTerminationBalanceInquiry, $this>
     */
    public function latestCalculationInquiry(): HasOne
    {
        return $this->hasOne(EarlyTerminationBalanceInquiry::class)
            ->ofMany(['id' => 'max'], fn ($query) => $query->whereNotNull('total_funding_amount'));
    }

    /**
     * @return HasMany<GlToGlTransaction, $this>
     */
    public function glToGlTransactions(): HasMany
    {
        return $this->hasMany(GlToGlTransaction::class);
    }

    /**
     * @return HasOne<GlToGlTransaction, $this>
     */
    public function latestEarlyTerminationTopUpTransaction(): HasOne
    {
        return $this->hasOne(GlToGlTransaction::class)
            ->ofMany(['id' => 'max'], fn ($query) => $query->whereIn('purpose', [
                GlToGlTransaction::PURPOSE_EARLY_TERMINATION_FLAT_SPREAD_TOP_UP,
                GlToGlTransaction::PURPOSE_EARLY_TERMINATION_CONTRACT_TOP_UP,
            ]));
    }

    /**
     * @return HasOne<GlToGlTransaction, $this>
     */
    public function latestEarlyTerminationFlatSpreadTopUpTransaction(): HasOne
    {
        return $this->hasOne(GlToGlTransaction::class)
            ->ofMany(['id' => 'max'], fn ($query) => $query->where(
                'purpose',
                GlToGlTransaction::PURPOSE_EARLY_TERMINATION_FLAT_SPREAD_TOP_UP,
            ));
    }

    /**
     * @return HasOne<GlToGlTransaction, $this>
     */
    public function latestEarlyTerminationContractTopUpTransaction(): HasOne
    {
        return $this->hasOne(GlToGlTransaction::class)
            ->ofMany(['id' => 'max'], fn ($query) => $query->where(
                'purpose',
                GlToGlTransaction::PURPOSE_EARLY_TERMINATION_CONTRACT_TOP_UP,
            ));
    }

    /**
     * @return MorphMany<ApiIntegrationLog, $this>
     */
    public function apiIntegrationLogs(): MorphMany
    {
        return $this->morphMany(ApiIntegrationLog::class, 'related');
    }

    /**
     * @return BelongsTo<ApiIntegrationLog, $this>
     */
    public function contractOutstandingApiLog(): BelongsTo
    {
        return $this->belongsTo(ApiIntegrationLog::class, 'contract_outstanding_api_log_id');
    }

    /**
     * @return HasMany<ReceivablePayment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(ReceivablePayment::class, 'insurance_receivable_id');
    }

    /**
     * @return HasMany<ReceivablePaymentRequest, $this>
     */
    public function paymentRequests(): HasMany
    {
        return $this->hasMany(ReceivablePaymentRequest::class, 'insurance_receivable_id');
    }

    /**
     * Remaining balance at the end of a cutoff date (bind it once): payments made after it are added back (owner decision D2).
     * date() because a datetime cast stores paid_at with a time part on SQLite; MySQL's DATE column is unaffected.
     */
    public static function remainingAtCutoffSql(): string
    {
        return '(insurance_receivables.remaining_receivable_amount + (select coalesce(sum(amount), 0) from receivable_payments where receivable_payments.insurance_receivable_id = insurance_receivables.id and date(receivable_payments.paid_at) > ?))';
    }

    /**
     * @return HasMany<ClaimStatusChangeRequest, $this>
     */
    public function claimStatusChangeRequests(): HasMany
    {
        return $this->hasMany(ClaimStatusChangeRequest::class);
    }

    /**
     * @return HasMany<ClaimFollowUp, $this>
     */
    public function claimFollowUps(): HasMany
    {
        return $this->hasMany(ClaimFollowUp::class);
    }

    /**
     * @return HasOne<ClaimFollowUp, $this>
     */
    public function latestClaimFollowUp(): HasOne
    {
        return $this->hasOne(ClaimFollowUp::class)->latestOfMany();
    }

    /**
     * @return HasMany<InsuranceCoverLetter, $this>
     */
    public function insuranceCoverLetters(): HasMany
    {
        return $this->hasMany(InsuranceCoverLetter::class);
    }

    /**
     * @return HasMany<CkpnWorkpaperItem, $this>
     */
    public function ckpnWorkpaperItems(): HasMany
    {
        return $this->hasMany(CkpnWorkpaperItem::class, 'insurance_receivable_id');
    }

    /**
     * @return HasManyThrough<CkpnAdjustment, CkpnWorkpaperItem, $this>
     */
    public function ckpnAdjustments(): HasManyThrough
    {
        return $this->hasManyThrough(
            CkpnAdjustment::class,
            CkpnWorkpaperItem::class,
            'insurance_receivable_id',
            'ckpn_workpaper_item_id',
            'id',
            'id',
        );
    }

    /**
     * @return HasMany<InsuranceReceivableStageLog, $this>
     */
    public function stageLogs(): HasMany
    {
        return $this->hasMany(InsuranceReceivableStageLog::class)->latest('created_at')->latest('id');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'origin_type' => 'string',
            'date_of_death' => 'date',
            'credit_limit' => 'decimal:2',
            'loan_outstanding' => 'decimal:2',
            'contract_outstanding_amount' => 'decimal:2',
            'contract_outstanding_requested_as_of' => 'date',
            'contract_outstanding_as_of' => 'date',
            'dpd' => 'integer',
            'start_period' => 'date',
            'end_period' => 'date',
            'receivable_formation_date' => 'date',
            'receivable_amount' => 'decimal:2',
            'remaining_receivable_amount' => 'decimal:2',
            'submitted_at' => 'datetime',
            'documents_completed_at' => 'datetime',
            'documents_expired_at' => 'datetime',
            'approved_at' => 'datetime',
            'inquiry_completed_at' => 'datetime',
            'early_termination_executed_at' => 'datetime',
            'early_termination_resolved_at' => 'datetime',
            'registered_at' => 'datetime',
            'sent_to_insurer_at' => 'date',
        ];
    }
}
