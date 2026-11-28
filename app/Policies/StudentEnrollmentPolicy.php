<?php

namespace App\Policies;

use App\Models\StudentEnrollment;
use App\Models\User;

class StudentEnrollmentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isActiveStaff(...User::STAFF_ROLES);
    }

    public function view(User $user, StudentEnrollment $studentEnrollment): bool
    {
        return $user->isActiveStaffFor($studentEnrollment, ...User::STAFF_ROLES);
    }

    public function create(User $user): bool
    {
        return $user->isActiveStaff(User::ROLE_SCHOOL_ADMIN);
    }

    public function update(User $user, StudentEnrollment $studentEnrollment): bool
    {
        return $user->isActiveStaffFor($studentEnrollment, User::ROLE_SCHOOL_ADMIN);
    }

    public function delete(User $user, StudentEnrollment $studentEnrollment): bool
    {
        return $user->isActiveStaffFor($studentEnrollment, User::ROLE_SCHOOL_ADMIN);
    }
}
