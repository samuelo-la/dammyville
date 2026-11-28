<?php

namespace App\Policies;

use App\Models\Invoice;
use App\Models\User;

class InvoicePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isActiveStaff(...User::STAFF_ROLES);
    }

    public function view(User $user, Invoice $invoice): bool
    {
        return $user->isActiveStaffFor($invoice, ...User::STAFF_ROLES);
    }

    public function create(User $user): bool
    {
        return $user->isActiveStaff(...User::STAFF_ROLES);
    }

    public function update(User $user, Invoice $invoice): bool
    {
        return $user->isActiveStaffFor($invoice, ...User::STAFF_ROLES);
    }

    public function delete(User $user, Invoice $invoice): bool
    {
        return false;
    }
}
