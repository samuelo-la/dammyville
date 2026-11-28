<?php

namespace App\Policies;

use App\Models\SchoolClass;
use App\Models\User;

class SchoolClassPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isActiveStaff(...User::STAFF_ROLES);
    }

    public function view(User $user, SchoolClass $schoolClass): bool
    {
        return $user->isActiveStaffFor($schoolClass, ...User::STAFF_ROLES);
    }

    public function create(User $user): bool
    {
        return $user->isActiveStaff(User::ROLE_SCHOOL_ADMIN);
    }

    public function update(User $user, SchoolClass $schoolClass): bool
    {
        return $user->isActiveStaffFor($schoolClass, User::ROLE_SCHOOL_ADMIN);
    }

    public function delete(User $user, SchoolClass $schoolClass): bool
    {
        return $user->isActiveStaffFor($schoolClass, User::ROLE_SCHOOL_ADMIN);
    }
}
