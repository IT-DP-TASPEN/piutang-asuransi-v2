<?php

namespace App\Policies;

use App\Models\CkpnParameterChange;
use App\Models\User;

/**
 * The parameter audit log is written by the observer only, never edited.
 */
class CkpnParameterChangePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('ViewAny:CkpnParameterChange');
    }

    public function view(User $user, CkpnParameterChange $ckpnParameterChange): bool
    {
        return $user->can('View:CkpnParameterChange');
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, CkpnParameterChange $ckpnParameterChange): bool
    {
        return false;
    }

    public function delete(User $user, CkpnParameterChange $ckpnParameterChange): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
