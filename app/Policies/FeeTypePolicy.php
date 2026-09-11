<?php

namespace App\Policies;

use App\Models\FeeType;
use App\Models\User;

class FeeTypePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->school_id !== null;
    }

    public function view(User $user, FeeType $feeType): bool
    {
        return (int) $user->school_id === (int) $feeType->school_id;
    }

    public function create(User $user): bool
    {
        return $user->school_id !== null;
    }

    public function update(User $user, FeeType $feeType): bool
    {
        return $this->view($user, $feeType);
    }

    public function delete(User $user, FeeType $feeType): bool
    {
        return $this->view($user, $feeType);
    }
}
