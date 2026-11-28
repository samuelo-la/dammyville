<?php

namespace App\Policies;

use App\Models\AcademicSession;
use App\Models\User;

class AcademicSessionPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isActiveStaff(...User::STAFF_ROLES);
    }

    public function view(User $user, AcademicSession $academicSession): bool
    {
        return $user->isActiveStaffFor($academicSession, ...User::STAFF_ROLES);
    }

    public function create(User $user): bool
    {
        return $user->isActiveStaff(User::ROLE_SCHOOL_ADMIN);
    }

    public function update(User $user, AcademicSession $academicSession): bool
    {
        return $user->isActiveStaffFor($academicSession, User::ROLE_SCHOOL_ADMIN);
    }

    public function delete(User $user, AcademicSession $academicSession): bool
    {
        return $user->isActiveStaffFor($academicSession, User::ROLE_SCHOOL_ADMIN);
    }
}
