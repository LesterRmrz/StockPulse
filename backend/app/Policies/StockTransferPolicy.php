<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\User;

class StockTransferPolicy
{
    /** Everyone may see transfers. */
    public function viewAny(User $user): bool
    {
        return true;
    }

    /**
     * Sending stock: admins and managers from anywhere, staff only from the
     * warehouses they work at (they're the ones picking it off the shelves).
     * The destination can be any warehouse.
     * $fromWarehouseId is optional so the frontend can ask "may I send stock
     * from anywhere?" with can('create', StockTransfer::class).
     */
    public function create(User $user, ?int $fromWarehouseId = null): bool
    {
        return $user->hasRole(Role::Admin, Role::Manager) || $user->worksAt($fromWarehouseId);
    }
}
