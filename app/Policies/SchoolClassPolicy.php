<?php

namespace App\Policies;

use App\Models\SchoolClass;
use App\Models\User;

class SchoolClassPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->school_id !== null;
    }

    public function view(User $user, SchoolClass $schoolClass): bool
    {
        return (int) $user->school_id === (int) $schoolClass->school_id;
    }

    public function create(User $user): bool
    {
        return $user->school_id !== null;
    }

    public function update(User $user, SchoolClass $schoolClass): bool
    {
        return $this->view($user, $schoolClass);
    }

    public function delete(User $user, SchoolClass $schoolClass): bool
    {
        return $this->view($user, $schoolClass);
    }
}
