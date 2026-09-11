<?php

namespace App\Policies;

use App\Models\StudentEnrollment;
use App\Models\User;

class StudentEnrollmentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->school_id !== null;
    }

    public function view(User $user, StudentEnrollment $studentEnrollment): bool
    {
        return (int) $user->school_id === (int) $studentEnrollment->school_id;
    }

    public function create(User $user): bool
    {
        return $user->school_id !== null;
    }

    public function update(User $user, StudentEnrollment $studentEnrollment): bool
    {
        return $this->view($user, $studentEnrollment);
    }

    public function delete(User $user, StudentEnrollment $studentEnrollment): bool
    {
        return $this->view($user, $studentEnrollment);
    }
}
