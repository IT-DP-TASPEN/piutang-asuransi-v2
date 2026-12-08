<?php

namespace App\Actions\InsuranceReceivable;

use App\Models\BranchOffice;
use App\Models\InsuranceReceivable;
use App\Models\User;
use App\Services\CoreBanking\CoreBankingClient;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Throwable;

class PerformLoanInquiryAction
{
    public function __construct(
        private readonly CoreBankingClient $coreBankingClient,
    ) {}

    public function handle(InsuranceReceivable $insuranceReceivable, User $user): InsuranceReceivable
    {
        if ($insuranceReceivable->isLegacyOrigin()) {
            throw ValidationException::withMessages([
                'origin_type' => 'Legacy receivables cannot run loan inquiry.',
            ]);
        }

        $result = $this->coreBankingClient->inquireLoan(
            accountNumber: $insuranceReceivable->loan_account_number,
            related: $insuranceReceivable,
            requestedBy: $user,
        );

        if ($result['response_code'] !== '00') {
            throw ValidationException::withMessages([
                'loan_account_number' => $result['description'] ?: 'Loan inquiry failed.',
            ]);
        }

        $data = $result['data'];
        $branchCode = $this->stringValue($data['branchCode'] ?? null);

        if ($branchCode === null) {
            throw ValidationException::withMessages([
                'loan_account_number' => 'Loan inquiry response does not include branchCode.',
            ]);
        }

        $isInitialInquiry = $insuranceReceivable->workflow_status === InsuranceReceivable::WORKFLOW_STATUS_DRAFT;
        $expectedBranchCode = $isInitialInquiry
            ? trim((string) $user->branchOffice?->branch_code)
            : trim((string) $insuranceReceivable->branch_code);

        if ((! $isInitialInquiry || ! $user->hasRole('super_admin'))
            && ($expectedBranchCode === '' || $expectedBranchCode !== $branchCode)) {
            throw ValidationException::withMessages([
                'loan_account_number' => "Loan branch {$branchCode} does not match ".($isInitialInquiry ? 'your' : 'receivable').' branch '.($expectedBranchCode ?: '(empty)').'.',
            ]);
        }

        $branchOffice = BranchOffice::query()
            ->where('branch_code', $branchCode)
            ->first();

        if (! $branchOffice) {
            throw ValidationException::withMessages([
                'loan_account_number' => "Branch code {$branchCode} is not registered.",
            ]);
        }

        if ($isInitialInquiry) {
            $this->assertEarlierRejectionHandedBack($insuranceReceivable, $branchCode, $data);
        }

        $loanOutstanding = $this->moneyValue($data['loanOutStanding'] ?? null);

        // Only the receivable being (re)entered is checked: approval re-inquiries must not fail on another row's input.
        $isEntry = in_array($insuranceReceivable->workflow_status, [
            InsuranceReceivable::WORKFLOW_STATUS_DRAFT,
            InsuranceReceivable::WORKFLOW_STATUS_RETURNED_TO_BRANCH_MAKER,
        ], true);

        if ($isEntry
            && (strcasecmp(trim((string) ($data['status'] ?? '')), 'Closed') === 0 || ($loanOutstanding !== null && (float) $loanOutstanding <= 0))) {
            throw ValidationException::withMessages([
                'loan_account_number' => "Loan {$insuranceReceivable->loan_account_number} is closed or has no outstanding balance.",
            ]);
        }

        if ($isEntry && InsuranceReceivable::loanHasActiveReceivable($insuranceReceivable->loan_account_number, $insuranceReceivable->id)) {
            throw ValidationException::withMessages([
                'loan_account_number' => "Loan {$insuranceReceivable->loan_account_number} already has an active receivable.",
            ]);
        }

        $startPeriod = $this->dateValue($data['startPeriod'] ?? null);

        if ($startPeriod !== null && $insuranceReceivable->date_of_death !== null && $insuranceReceivable->date_of_death->toDateString() < $startPeriod) {
            throw ValidationException::withMessages([
                'date_of_death' => "Date of death is before the loan start date {$startPeriod}.",
            ]);
        }

        $insuranceReceivable->forceFill([
            'branch_office_id' => $isInitialInquiry ? $branchOffice->id : $insuranceReceivable->branch_office_id,
            'branch_code' => $isInitialInquiry ? $branchCode : $expectedBranchCode,
            'loan_account_number' => $this->stringValue($data['accountNumber'] ?? null) ?? $insuranceReceivable->loan_account_number,
            'alt_number' => $this->stringValue($data['altNumber'] ?? null),
            'cif_no' => $this->stringValue($data['cifNo'] ?? null),
            'cif_no_alt' => $this->stringValue($data['cifNoAlt'] ?? null),
            'customer_name' => $this->stringValue($data['customerName'] ?? null),
            'collectability' => $this->stringValue($data['collectability'] ?? null),
            'dpd' => $this->integerValue($data['dpd'] ?? null),
            'product_id' => $this->stringValue($data['productID'] ?? null),
            'product_name' => $this->stringValue($data['productName'] ?? null),
            'saving_account_for_loan_repayment' => $this->stringValue($data['saForLoanRepayment'] ?? null),
            'start_period' => $startPeriod,
            'end_period' => $this->dateValue($data['endPeriod'] ?? null),
            'credit_limit' => $this->moneyValue($data['creditLimit'] ?? null),
            'loan_outstanding' => $loanOutstanding,
            'receivable_amount' => $insuranceReceivable->receivable_amount ?? $loanOutstanding,
        ])->save();

        return $insuranceReceivable->refresh();
    }

    /**
     * A rejected receivable hands its loan back through restore RPAs approved in Fincloud. Until then the loan still
     * shows OPER or kolek 5, and a new receivable built on that state breaks when the restore is approved later.
     *
     * @param  array<string, mixed>  $data
     */
    private function assertEarlierRejectionHandedBack(InsuranceReceivable $insuranceReceivable, string $branchCode, array $data): void
    {
        $onOper = strtoupper(trim((string) ($data['saForLoanRepayment'] ?? ''))) === $branchCode.'000OPER';
        $atFive = trim((string) ($data['collectability'] ?? '')) === '5';

        if (! $onOper && ! $atFive) {
            return;
        }

        $rejected = InsuranceReceivable::query()
            ->where('loan_account_number', $insuranceReceivable->loan_account_number)
            ->whereKeyNot($insuranceReceivable->getKey())
            ->whereIn('workflow_status', [InsuranceReceivable::WORKFLOW_STATUS_REJECTED, InsuranceReceivable::WORKFLOW_STATUS_CANCELLED])
            ->where(fn ($query) => $query
                ->when($onOper, fn ($query) => $query->orWhereNotNull('original_saving_account_for_loan_repayment'))
                ->when($atFive, fn ($query) => $query->orWhereNotNull('original_collectability')))
            ->latest('id')
            ->first();

        if ($rejected instanceof InsuranceReceivable) {
            throw ValidationException::withMessages([
                'loan_account_number' => "Loan {$insuranceReceivable->loan_account_number} is still ".($onOper ? 'on the branch OPER account' : 'at collectability 5')
                    ." from rejected receivable #{$rejected->id}. Approve its restore in Fincloud, then retry the inquiry.",
            ]);
        }
    }

    private function stringValue(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return trim((string) $value);
    }

    private function integerValue(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (int) $value;
    }

    private function moneyValue(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_string($value)) {
            return str_replace(',', '', $value);
        }

        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            return number_format($value, 2, '.', '');
        }

        return (string) $value;
    }

    private function dateValue(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            $stringValue = (string) $value;

            if (preg_match('/^\d{8}$/', $stringValue) === 1) {
                return CarbonImmutable::createFromFormat('Ymd', $stringValue)->toDateString();
            }

            return CarbonImmutable::parse($stringValue)->toDateString();
        } catch (Throwable) {
            return null;
        }
    }
}
