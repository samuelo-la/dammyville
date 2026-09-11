<?php

namespace App\Policies;

use App\Models\AcademicSession;
use App\Models\User;

class AcademicSessionPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->school_id !== null;
    }

    public function view(User $user, AcademicSession $academicSession): bool
    {
        return (int) $user->school_id === (int) $academicSession->school_id;
    }

    public function create(User $user): bool
    {
        return $user->school_id !== null;
    }

    public function update(User $user, AcademicSession $academicSession): bool
    {
        return $this->view($user, $academicSession);
    }

    public function delete(User $user, AcademicSession $academicSession): bool
    {
        return $this->view($user, $academicSession);
    }
}
