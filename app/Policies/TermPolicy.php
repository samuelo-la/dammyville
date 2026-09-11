<?php

namespace App\Policies;

use App\Models\Term;
use App\Models\User;

class TermPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->school_id !== null;
    }

    public function view(User $user, Term $term): bool
    {
        return (int) $user->school_id === (int) $term->school_id;
    }

    public function create(User $user): bool
    {
        return $user->school_id !== null;
    }

    public function update(User $user, Term $term): bool
    {
        return $this->view($user, $term);
    }

    public function delete(User $user, Term $term): bool
    {
        return $this->view($user, $term);
    }
}
