<?php

namespace App\Http\Resources;

use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PurchaseOrder */
class PurchaseOrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'po_number' => $this->po_number,
            'status' => $this->status->value,
            'supplier' => $this->whenLoaded('supplier', fn () => [
                'id' => $this->supplier->id,
                'name' => $this->supplier->name,
                'lead_time_days' => $this->supplier->lead_time_days,
            ]),
            'warehouse' => $this->whenLoaded('warehouse', fn () => [
                'id' => $this->warehouse->id,
                'code' => $this->warehouse->code,
                'name' => $this->warehouse->name,
            ]),
            'total' => $this->total,
            // Late = still waiting for goods after the expected date
            'is_overdue' => $this->status->canReceive() && $this->expected_at?->isBefore(today()),
            'ordered_at' => $this->ordered_at,
            'expected_at' => $this->expected_at?->toDateString(),
            'received_at' => $this->received_at,
            'cancelled_at' => $this->cancelled_at,
            'created_by' => $this->whenLoaded('creator', fn () => $this->creator?->name),
            // List page: totals from withSum (subqueries), so items aren't loaded
            'units_ordered' => $this->whenHas('units_ordered', fn ($value) => (int) $value),
            'units_received' => $this->whenHas('units_received', fn ($value) => (int) $value),
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn (PurchaseOrderItem $item) => [
                'id' => $item->id,
                'product' => [
                    'id' => $item->product->id,
                    'sku' => $item->product->sku,
                    'name' => $item->product->name,
                ],
                'quantity_ordered' => $item->quantity_ordered,
                'quantity_received' => $item->quantity_received,
                'unit_cost' => $item->unit_cost,
            ])),
            'movements' => StockMovementResource::collection($this->whenLoaded('stockMovements')),
            'created_at' => $this->created_at,
        ];
    }
}
