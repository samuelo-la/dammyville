<?php

namespace App\Policies;

use App\Models\FeeType;
use App\Models\User;

class FeeTypePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isActiveStaff(...User::STAFF_ROLES);
    }

    public function view(User $user, FeeType $feeType): bool
    {
        return $user->isActiveStaffFor($feeType, ...User::STAFF_ROLES);
    }

    public function create(User $user): bool
    {
        return $user->isActiveStaff(User::ROLE_SCHOOL_ADMIN);
    }

    public function update(User $user, FeeType $feeType): bool
    {
        return $user->isActiveStaffFor($feeType, User::ROLE_SCHOOL_ADMIN);
    }

    public function delete(User $user, FeeType $feeType): bool
    {
        return $user->isActiveStaffFor($feeType, User::ROLE_SCHOOL_ADMIN);
    }
}
