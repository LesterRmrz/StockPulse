<?php

namespace App\Services;

use App\Enums\MovementType;
use App\Enums\PurchaseOrderStatus;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Buying stock from a supplier.
 *
 *   create  -> draft (can still be edited)
 *   submit  -> ordered (sent to the supplier; no more edits)
 *   receive -> partially_received / received (each delivery adds stock through
 *              InventoryService, as "receipt" rows in the ledger)
 *   cancel  -> cancelled (only before anything has arrived)
 */
class PurchaseOrderService
{
    public function __construct(private readonly InventoryService $inventory) {}

    /**
     * @param  array{supplier_id: int, warehouse_id: int, expected_at?: ?string,
     *               items: array<int, array{product_id: int, quantity: int, unit_cost: string}>}  $data
     */
    public function create(array $data, User $user): PurchaseOrder
    {
        return DB::transaction(function () use ($data, $user) {
            $po = PurchaseOrder::create([
                // The real number needs the id, so start with a unique placeholder
                'po_number' => 'TMP-'.Str::random(16),
                'supplier_id' => $data['supplier_id'],
                'warehouse_id' => $data['warehouse_id'],
                'status' => PurchaseOrderStatus::Draft,
                'expected_at' => $data['expected_at'] ?? null,
                'created_by' => $user->id,
            ]);
            $po->update(['po_number' => 'PO-'.(1000 + $po->id)]);

            $this->replaceItems($po, $data['items']);

            return $po;
        });
    }

    /** Only drafts can be edited: once ordered, the supplier has the list. */
    public function update(PurchaseOrder $po, array $data): PurchaseOrder
    {
        return DB::transaction(function () use ($po, $data) {
            $po = $this->lockAndCheck($po, fn (PurchaseOrderStatus $s) => $s === PurchaseOrderStatus::Draft, 'Only draft purchase orders can be edited.');

            $po->update([
                'supplier_id' => $data['supplier_id'],
                'warehouse_id' => $data['warehouse_id'],
                'expected_at' => $data['expected_at'] ?? null,
            ]);
            $this->replaceItems($po, $data['items']);

            return $po;
        });
    }

    /** draft -> ordered. If no date was given, expect it after the supplier's lead time. */
    public function submit(PurchaseOrder $po): PurchaseOrder
    {
        return DB::transaction(function () use ($po) {
            $po = $this->lockAndCheck($po, fn (PurchaseOrderStatus $s) => $s === PurchaseOrderStatus::Draft, 'Only drafts can be sent to the supplier.');

            $po->update([
                'status' => PurchaseOrderStatus::Ordered,
                'ordered_at' => now(),
                'expected_at' => $po->expected_at ?? now()->addDays($po->supplier->lead_time_days),
            ]);

            return $po;
        });
    }

    /**
     * Record a delivery. $quantities is purchase_order_item_id => units that
     * arrived *this time*; it can be less than what's outstanding (a partial
     * delivery), never more.
     *
     * @param  array<int, int>  $quantities
     */
    public function receive(PurchaseOrder $po, array $quantities, User $user): PurchaseOrder
    {
        return DB::transaction(function () use ($po, $quantities, $user) {
            // Lock the PO row: if two people click "Receive" at the same moment,
            // the second waits here and then sees the first one's quantities, so
            // the same delivery can't be counted twice.
            $po = $this->lockAndCheck($po, fn (PurchaseOrderStatus $s) => $s->canReceive(), 'This purchase order is not waiting for a delivery.');
            $items = $po->items()->with('product:id,sku')->get()->keyBy('id');

            $changes = [];
            $unitCosts = [];
            foreach ($quantities as $itemId => $quantity) {
                $item = $items->get($itemId);
                if (! $item || $quantity <= 0) {
                    continue;
                }

                $outstanding = $item->quantity_ordered - $item->quantity_received;
                if ($quantity > $outstanding) {
                    throw ValidationException::withMessages([
                        'items' => "Only {$outstanding} more of {$item->product->sku} can be received on this order.",
                    ]);
                }

                $item->increment('quantity_received', $quantity);
                $changes[$item->product_id] = $quantity;
                $unitCosts[$item->product_id] = (string) $item->unit_cost;
            }

            if (! $changes) {
                throw ValidationException::withMessages(['items' => 'Enter how many units arrived for at least one product.']);
            }

            // The stock itself goes through the one service allowed to change it
            $this->inventory->recordMany($po->warehouse_id, $changes, MovementType::Receipt, $user, $po, null, $unitCosts);

            $complete = $items->every(fn ($item) => $item->quantity_received >= $item->quantity_ordered);
            $po->update([
                'status' => $complete ? PurchaseOrderStatus::Received : PurchaseOrderStatus::PartiallyReceived,
                'received_at' => $complete ? now() : null,
            ]);

            return $po;
        });
    }

    public function cancel(PurchaseOrder $po): PurchaseOrder
    {
        return DB::transaction(function () use ($po) {
            $po = $this->lockAndCheck($po, fn (PurchaseOrderStatus $s) => $s->canCancel(), 'Stock has already arrived for this purchase order, so it can\'t be cancelled.');

            $po->update(['status' => PurchaseOrderStatus::Cancelled, 'cancelled_at' => now()]);

            return $po;
        });
    }

    /** Re-reads the PO with a row lock (inside the caller's transaction), then checks its status. */
    private function lockAndCheck(PurchaseOrder $po, callable $allowed, string $message): PurchaseOrder
    {
        $po = PurchaseOrder::query()->lockForUpdate()->findOrFail($po->id);

        if (! $allowed($po->status)) {
            throw ValidationException::withMessages(['status' => $message]);
        }

        return $po;
    }

    /** @param  array<int, array{product_id: int, quantity: int, unit_cost: string}>  $items */
    private function replaceItems(PurchaseOrder $po, array $items): void
    {
        $po->items()->delete();

        $totalCents = 0;
        foreach ($items as $item) {
            $po->items()->create([
                'product_id' => $item['product_id'],
                'quantity_ordered' => $item['quantity'],
                'unit_cost' => $item['unit_cost'],
            ]);
            $totalCents += Money::toCents($item['unit_cost']) * $item['quantity'];
        }

        $po->update(['total' => Money::fromCents($totalCents)]);
    }
}
