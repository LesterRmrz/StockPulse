<?php

namespace App\Events;

use App\Enums\StockStatus;
use App\Models\StockMovement;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * One new ledger row: a quantity changed somewhere. Sent by InventoryService
 * for every movement, so screens showing stock can refresh themselves.
 *
 * ShouldBroadcast: queued, then sent to Reverb by the queue worker, so a slow
 *   or stopped Reverb never slows down (or breaks) the request that saved it.
 * ShouldDispatchAfterCommit: held back until the database transaction commits.
 *   If the order rolls back (one line short), nothing is announced.
 */
class StockLevelChanged implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public StockMovement $movement) {}

    /** Everyone watching this warehouse. routes/channels.php decides who may listen. */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('warehouse.'.$this->movement->warehouse_id)];
    }

    /** The name the frontend listens for: .listen('.stock.changed', ...) */
    public function broadcastAs(): string
    {
        return 'stock.changed';
    }

    public function broadcastWith(): array
    {
        $movement = $this->movement->loadMissing([
            'product' => fn ($q) => $q->withTrashed(),
            'warehouse',
            'user',
            'reference',
        ]);
        $reorderPoint = (int) $movement->product->stockLevels()
            ->where('warehouse_id', $movement->warehouse_id)
            ->value('reorder_point');
        $reference = $movement->reference;

        return [
            'id' => $movement->id,
            'type' => $movement->type->value,
            'product' => ['id' => $movement->product->id, 'sku' => $movement->product->sku, 'name' => $movement->product->name],
            'warehouse' => ['id' => $movement->warehouse->id, 'code' => $movement->warehouse->code],
            'quantity_change' => $movement->quantity_change,
            'quantity_after' => $movement->quantity_after,
            'status' => StockStatus::for($movement->quantity_after, $reorderPoint)->value,
            'reference' => $reference ? [
                'type' => $movement->reference_type,
                'id' => $movement->reference_id,
                // SP-10234, PO-1746 or TR-1003
                'label' => match ($movement->reference_type) {
                    'order' => $reference->order_number,
                    'purchase_order' => $reference->po_number,
                    'stock_transfer' => $reference->transfer_number,
                    default => null,
                },
            ] : null,
            'user' => $movement->user?->name,
            'note' => $movement->note,
            'created_at' => $movement->created_at,
        ];
    }
}
