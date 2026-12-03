<?php

namespace App\Http\Resources;

use App\Models\Order;
use App\Models\OrderItem;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Order */
class OrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'order_number' => $this->order_number,
            'status' => $this->status->value,
            'channel' => $this->channel->value,
            'customer' => $this->whenLoaded('customer', fn () => [
                'id' => $this->customer->id,
                'name' => $this->customer->name,
                'email' => $this->customer->email,
                'city' => $this->customer->city,
            ]),
            'warehouse' => $this->whenLoaded('warehouse', fn () => [
                'id' => $this->warehouse->id,
                'code' => $this->warehouse->code,
            ]),
            // Who placed it: a person, "Order simulator", or null (seeded history)
            'placed_by' => $this->whenLoaded('user', fn () => $this->user?->name),
            'subtotal' => $this->subtotal,
            'shipping_fee' => $this->shipping_fee,
            'total' => $this->total,
            'units' => $this->whenHas('units', fn ($value) => (int) $value),
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn (OrderItem $item) => [
                'id' => $item->id,
                'product' => [
                    'id' => $item->product->id,
                    'sku' => $item->product->sku,
                    'name' => $item->product->name,
                ],
                'quantity' => $item->quantity,
                'unit_price' => $item->unit_price,
                'unit_cost' => $item->unit_cost,
                'line_total' => $item->line_total,
            ])),
            // Profit on the items, from the prices copied at the time of sale
            'gross_profit' => $this->whenLoaded('items', fn () => Money::fromCents($this->items->sum(
                fn (OrderItem $item) => (Money::toCents($item->unit_price) - Money::toCents($item->unit_cost)) * $item->quantity
            ))),
            'movements' => StockMovementResource::collection($this->whenLoaded('stockMovements')),
            'placed_at' => $this->placed_at,
            'fulfilled_at' => $this->fulfilled_at,
            'cancelled_at' => $this->cancelled_at,
            'refunded_at' => $this->refunded_at,
            // Last moment a refund is allowed (null until it ships). The UI hides Refund after it.
            'refundable_until' => $this->refundableUntil(),
        ];
    }
}
