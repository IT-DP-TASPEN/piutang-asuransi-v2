<?php

namespace App\Policies;

use App\Models\ClaimFollowUp;
use App\Models\InsuranceReceivable;
use App\Models\User;

/**
 * A follow-up is part of its receivable: whoever may see the receivable may see it. Mutations go through
 * ClaimFollowUpAction's role checks.
 */
class ClaimFollowUpPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('viewAny', InsuranceReceivable::class);
    }

    public function view(User $user, ClaimFollowUp $claimFollowUp): bool
    {
        return $user->can('view', $claimFollowUp->insuranceReceivable);
    }
}
