<?php

namespace App\Policies;

use App\Models\Term;
use App\Models\User;

class TermPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isActiveStaff(...User::STAFF_ROLES);
    }

    public function view(User $user, Term $term): bool
    {
        return $user->isActiveStaffFor($term, ...User::STAFF_ROLES);
    }

    public function create(User $user): bool
    {
        return $user->isActiveStaff(User::ROLE_SCHOOL_ADMIN);
    }

    public function update(User $user, Term $term): bool
    {
        return $user->isActiveStaffFor($term, User::ROLE_SCHOOL_ADMIN);
    }

    public function delete(User $user, Term $term): bool
    {
        return $user->isActiveStaffFor($term, User::ROLE_SCHOOL_ADMIN);
    }
}
