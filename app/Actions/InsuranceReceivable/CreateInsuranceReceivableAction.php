<?php

namespace App\Actions\InsuranceReceivable;

use App\Models\InsuranceReceivable;
use App\Models\User;
use App\Services\InsuranceReceivable\InsuranceReceivableInquiryDispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class CreateInsuranceReceivableAction
{
    public function __construct(
        private readonly PrepareInsuranceReceivableDraftAction $prepareInsuranceReceivableDraftAction,
        private readonly InsuranceReceivableInquiryDispatcher $inquiryDispatcher,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data, User $user): InsuranceReceivable
    {
        // A new receivable would refund this loan's post-death payments again while Accounting settles them by hand.
        if (InsuranceReceivable::loanHasOpenAccountingFollowUp((string) ($data['loan_account_number'] ?? ''))) {
            throw ValidationException::withMessages([
                'loan_account_number' => 'An earlier receivable of this loan has an open Accounting follow-up. Ask Accounting to close it first.',
            ]);
        }

        if (InsuranceReceivable::loanHasActiveReceivable((string) ($data['loan_account_number'] ?? ''))) {
            throw ValidationException::withMessages([
                'loan_account_number' => 'This loan already has an active receivable.',
            ]);
        }

        if (blank($data['policy_number'] ?? null)) {
            throw ValidationException::withMessages([
                'policy_number' => 'Nomor Polis/Sertifikat wajib diisi.',
            ]);
        }

        if (isset($data['date_of_death']) && Carbon::parse($data['date_of_death'])->isAfter(today())) {
            throw ValidationException::withMessages([
                'date_of_death' => 'Date of death cannot be in the future.',
            ]);
        }

        $receivable = InsuranceReceivable::query()->create(
            $this->prepareInsuranceReceivableDraftAction->handle($data, $user),
        );

        $this->inquiryDispatcher->dispatch($receivable);

        return $receivable->refresh();
    }
}
