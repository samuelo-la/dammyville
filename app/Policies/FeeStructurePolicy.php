<?php

namespace App\Policies;

use App\Models\FeeStructure;
use App\Models\User;

class FeeStructurePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->school_id !== null;
    }

    public function view(User $user, FeeStructure $feeStructure): bool
    {
        return (int) $user->school_id === (int) $feeStructure->school_id;
    }

    public function create(User $user): bool
    {
        return $user->school_id !== null;
    }

    public function update(User $user, FeeStructure $feeStructure): bool
    {
        return $this->view($user, $feeStructure);
    }

    public function delete(User $user, FeeStructure $feeStructure): bool
    {
        return $this->view($user, $feeStructure);
    }
}
