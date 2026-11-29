<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\Order;
use App\Models\User;

/**
 * Selling, taking payment and shipping are everyday work: every role.
 * Cancelling and refunding give money back, so they're for admins and managers.
 */
class OrderPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    /** Place an order, mark it paid, fulfil it. */
    public function create(User $user): bool
    {
        return true;
    }

    public function fulfil(User $user, Order $order): bool
    {
        return true;
    }

    /** Cancel or refund. $order is optional so the frontend can ask "may I at all?". */
    public function cancel(User $user, ?Order $order = null): bool
    {
        return $user->hasRole(Role::Admin, Role::Manager);
    }
}
