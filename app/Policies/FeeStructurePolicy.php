<?php

namespace App\Policies;

use App\Models\FeeStructure;
use App\Models\User;

class FeeStructurePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isActiveStaff(...User::STAFF_ROLES);
    }

    public function view(User $user, FeeStructure $feeStructure): bool
    {
        return $user->isActiveStaffFor($feeStructure, ...User::STAFF_ROLES);
    }

    public function create(User $user): bool
    {
        return $user->isActiveStaff(User::ROLE_SCHOOL_ADMIN);
    }

    public function update(User $user, FeeStructure $feeStructure): bool
    {
        return $user->isActiveStaffFor($feeStructure, User::ROLE_SCHOOL_ADMIN);
    }

    public function delete(User $user, FeeStructure $feeStructure): bool
    {
        return $user->isActiveStaffFor($feeStructure, User::ROLE_SCHOOL_ADMIN);
    }
}
