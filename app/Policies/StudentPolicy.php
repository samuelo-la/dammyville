<?php

namespace App\Policies;

use App\Models\Student;
use App\Models\User;

class StudentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isActiveStaff(...User::STAFF_ROLES);
    }

    public function view(User $user, Student $student): bool
    {
        return $user->isActiveStaffFor($student, ...User::STAFF_ROLES);
    }

    public function create(User $user): bool
    {
        return $user->isActiveStaff(User::ROLE_SCHOOL_ADMIN);
    }

    public function update(User $user, Student $student): bool
    {
        return $user->isActiveStaffFor($student, User::ROLE_SCHOOL_ADMIN);
    }

    public function delete(User $user, Student $student): bool
    {
        return false;
    }
}
