<?php

use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Facades\Broadcast;

/*
 * Who may listen to which private channel.
 *
 * Before subscribing, the browser asks POST /api/broadcasting/auth "may I
 * join private-dashboard?". Laravel runs the matching function below with the
 * signed-in user: true = allowed (Reverb gets a signed OK), false = 403.
 */

// New orders, order steps and simulator changes. Every signed-in user sees them.
Broadcast::channel('dashboard', fn (User $user) => true);

// Stock changes and low-stock alerts for one warehouse. Everyone, for now.
// This is where "staff only see their own warehouses" would go (M2 exercise 3).
Broadcast::channel('warehouse.{warehouse}', fn (User $user, Warehouse $warehouse) => true);
