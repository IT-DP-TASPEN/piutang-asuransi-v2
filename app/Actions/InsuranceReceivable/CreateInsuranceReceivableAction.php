<?php

namespace App\Actions\InsuranceReceivable;

use App\Models\InsuranceReceivable;
use App\Models\User;
use App\Services\InsuranceReceivable\InsuranceReceivableInquiryDispatcher;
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

        $receivable = InsuranceReceivable::query()->create(
            $this->prepareInsuranceReceivableDraftAction->handle($data, $user),
        );

        $this->inquiryDispatcher->dispatch($receivable);

        return $receivable->refresh();
    }
}
