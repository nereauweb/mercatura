<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Customer;
use App\Models\User;

/** Admin panel access to customers: the "orders.manage" permission (CoreSeeder). */
final class CustomerPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('orders.manage');
    }

    public function view(User $user, Customer $customer): bool
    {
        return $user->can('orders.manage');
    }

    public function create(User $user): bool
    {
        return false;
    }

    /** An erased customer is only the heading of old invoices: nothing left to edit. */
    public function update(User $user, Customer $customer): bool
    {
        return $user->can('orders.manage') && $customer->erased_at === null;
    }

    public function exportData(User $user, Customer $customer): bool
    {
        return $user->hasRole('admin') && $user->can('orders.manage');
    }

    /** Not to be undone: the admin role, not only the permission on orders. */
    public function eraseData(User $user, Customer $customer): bool
    {
        return $user->hasRole('admin') && $user->can('orders.manage');
    }

    public function delete(User $user, Customer $customer): bool
    {
        return false;
    }
}
