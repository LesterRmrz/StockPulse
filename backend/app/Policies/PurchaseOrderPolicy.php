<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\PurchaseOrder;
use App\Models\User;

/**
 * Deciding what to buy (and spending money) is for admins and managers.
 * Unloading a delivery truck is everyday warehouse work, so every role can receive.
 */
class PurchaseOrderPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    /** Create, edit drafts, send to the supplier, cancel. */
    public function create(User $user): bool
    {
        return $user->hasRole(Role::Admin, Role::Manager);
    }

    public function update(User $user, PurchaseOrder $purchaseOrder): bool
    {
        return $this->create($user);
    }

    public function receive(User $user, ?PurchaseOrder $purchaseOrder = null): bool
    {
        return true;
    }
}
