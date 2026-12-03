<?php

namespace App\Events;

use App\Models\Order;

/** The order fields both order events send, so the frontend gets one shape. */
final class OrderBroadcast
{
    public static function payload(Order $order): array
    {
        $order->loadMissing(['customer', 'warehouse', 'user'])->loadSum('items as units', 'quantity');

        return [
            'id' => $order->id,
            'order_number' => $order->order_number,
            'status' => $order->status->value,
            'channel' => $order->channel->value,
            'customer' => $order->customer->name,
            'warehouse' => $order->warehouse->code,
            'units' => (int) $order->units,
            'total' => $order->total,
            'placed_by' => $order->user?->name,
            'updated_at' => $order->updated_at,
        ];
    }
}
