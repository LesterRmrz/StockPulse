<?php

namespace App\Events;

use App\Enums\StockStatus;
use App\Models\StockLevel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A stock level just got worse: ok -> low, low -> critical, or anything -> out.
 * Only sent when the status changes, not on every sale while it stays low,
 * so the alert appears once per step down.
 */
class LowStockDetected implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public StockLevel $level,
        public StockStatus $status,
        public int $quantity,
    ) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('warehouse.'.$this->level->warehouse_id)];
    }

    public function broadcastAs(): string
    {
        return 'stock.low';
    }

    public function broadcastWith(): array
    {
        $level = $this->level->loadMissing(['product' => fn ($q) => $q->withTrashed(), 'warehouse']);

        return [
            'product' => ['id' => $level->product->id, 'sku' => $level->product->sku, 'name' => $level->product->name],
            'warehouse' => ['id' => $level->warehouse->id, 'code' => $level->warehouse->code],
            // The values at the moment it happened (the row may have changed again since)
            'quantity' => $this->quantity,
            'reorder_point' => $level->reorder_point,
            'status' => $this->status->value,
        ];
    }
}
