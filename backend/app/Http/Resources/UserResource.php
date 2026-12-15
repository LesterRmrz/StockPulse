<?php

namespace App\Http\Resources;

use App\Models\Product;
use App\Models\StockLevel;
use App\Models\StockTransfer;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The JSON shape of a user sent to the frontend. Resources decide exactly
 * which fields leave the server (never the password hash or remember token).
 *
 * @mixin User
 */
class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        // The policies are asked about every warehouse below. Loading this user's
        // warehouses once lets User::worksAt() answer from memory: 2 queries in
        // total, instead of 2 per warehouse.
        $loadedHere = ! $this->resource->relationLoaded('warehouses');
        $this->resource->loadMissing('warehouses');
        $warehouseIds = Warehouse::query()->orderBy('id')->pluck('id');

        $data = [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'role' => $this->role->value,
            'role_label' => $this->role->label(),
            'is_demo' => $this->is_demo,
            // What this user may do, answered by the policies. The frontend uses
            // these to hide buttons; the API still checks every request itself.
            'can' => [
                'manage_catalog' => $this->resource->can('create', Product::class),
                'manage_warehouses' => $this->resource->can('create', Warehouse::class),
                'adjust_stock' => $this->resource->can('adjust', StockLevel::class),
                // Staff may adjust only where they work, so the Adjust button is per row.
                // Asking the policy for each warehouse keeps the rule in one place.
                'adjust_stock_warehouse_ids' => $warehouseIds
                    ->filter(fn (int $id) => $this->resource->can('adjust', [StockLevel::class, $id]))
                    ->values(),
                'transfer_stock' => $this->resource->can('create', StockTransfer::class),
                // ...and the warehouses they may send stock from (the New transfer "From" list)
                'transfer_stock_from_warehouse_ids' => $warehouseIds
                    ->filter(fn (int $id) => $this->resource->can('create', [StockTransfer::class, $id]))
                    ->values(),
                'edit_reorder_settings' => $this->resource->can('update', StockLevel::class),
                'manage_purchasing' => $this->resource->can('create', PurchaseOrder::class),
                'receive_stock' => $this->resource->can('receive', PurchaseOrder::class),
                'place_orders' => $this->resource->can('create', Order::class),
                'cancel_orders' => $this->resource->can('cancel', Order::class),
                'control_simulator' => $this->resource->can('control-simulator'),
                'export_reports' => $this->resource->can('export-reports'),
            ],
        ];

        // Don't leave the list on the user: a later check on the same object
        // (e.g. in a test, after attaching a warehouse) must not see a stale copy.
        if ($loadedHere) {
            $this->resource->unsetRelation('warehouses');
        }

        return $data;
    }
}
