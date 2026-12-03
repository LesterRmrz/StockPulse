<?php

namespace App\Services;

use App\Enums\MovementType;
use App\Enums\OrderStatus;
use App\Enums\SalesChannel;
use App\Events\OrderPlaced;
use App\Events\OrderStatusChanged;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Selling. The order simulator (M4) will place orders through this same class.
 *
 * Stock is taken when the order is PLACED, not when it ships (docs/PLAN.md,
 * rule 2): two customers can't both buy the last unit, because the second one
 * waits for the first one's row lock and then sees 0.
 *
 *   place    -> paid (or pending), stock deducted ("sale" rows)
 *   markPaid -> pending becomes paid
 *   fulfil   -> paid becomes fulfilled (packed and shipped)
 *   cancel   -> before shipping; stock goes back ("return" rows)
 *   refund   -> after shipping, within 30 days; stock goes back only if it can be sold again
 */
class OrderService
{
    public function __construct(private readonly InventoryService $inventory) {}

    /**
     * @param  array{customer_id: int, warehouse_id: int, channel: string, paid?: bool,
     *               items: array<int, array{product_id: int, quantity: int}>}  $data
     */
    public function place(array $data, ?User $user = null): Order
    {
        return DB::transaction(function () use ($data, $user) {
            // product_id => quantity (merges duplicate lines)
            $quantities = [];
            foreach ($data['items'] as $line) {
                $quantities[$line['product_id']] = ($quantities[$line['product_id']] ?? 0) + $line['quantity'];
            }

            // Prices are copied onto the order now, so a price change next month
            // doesn't rewrite this order's revenue and profit.
            $products = Product::query()->findMany(array_keys($quantities))->keyBy('id');
            $channel = SalesChannel::from($data['channel']);

            $order = Order::create([
                'order_number' => 'TMP-'.Str::random(16),
                'customer_id' => $data['customer_id'],
                'warehouse_id' => $data['warehouse_id'],
                'user_id' => $user?->id, // who placed it (a person, or the simulator's user)
                'channel' => $channel,
                'status' => ($data['paid'] ?? true) ? OrderStatus::Paid : OrderStatus::Pending,
                'placed_at' => now(),
            ]);
            $order->update(['order_number' => 'SP-'.(10000 + $order->id)]);

            $subtotalCents = 0;
            $unitCosts = [];
            foreach ($quantities as $productId => $quantity) {
                $product = $products[$productId];
                $lineCents = Money::toCents($product->sell_price) * $quantity;
                $subtotalCents += $lineCents;
                $unitCosts[$productId] = (string) $product->cost_price;

                $order->items()->create([
                    'product_id' => $productId,
                    'quantity' => $quantity,
                    'unit_price' => $product->sell_price,
                    'unit_cost' => $product->cost_price,
                    'line_total' => Money::fromCents($lineCents),
                ]);
            }

            $shippingCents = $channel->shippingFeeCents($subtotalCents);
            $order->update([
                'subtotal' => Money::fromCents($subtotalCents),
                'shipping_fee' => Money::fromCents($shippingCents),
                'total' => Money::fromCents($subtotalCents + $shippingCents),
            ]);

            // Negative changes: take the units off the shelf. If any line is
            // short, InsufficientStockException rolls back the whole order,
            // including the order row created above.
            $this->inventory->recordMany(
                $order->warehouse_id,
                array_map(fn (int $quantity) => -$quantity, $quantities),
                MovementType::Sale,
                $user,
                $order, // the ledger's "reference" column links back to this order
                null,
                $unitCosts,
            );

            // Sent after the commit (see the event), so only orders that really exist are announced
            OrderPlaced::dispatch($order);

            return $order;
        });
    }

    public function markPaid(Order $order): Order
    {
        return DB::transaction(function () use ($order) {
            $order = $this->lockAndCheck($order, fn (OrderStatus $s) => $s->canMarkPaid(), 'Only pending orders can be marked as paid.');
            $order->update(['status' => OrderStatus::Paid]);
            OrderStatusChanged::dispatch($order);

            return $order;
        });
    }

    public function fulfil(Order $order): Order
    {
        return DB::transaction(function () use ($order) {
            $order = $this->lockAndCheck($order, fn (OrderStatus $s) => $s->canFulfil(), 'Only paid orders can be fulfilled.');
            $order->update(['status' => OrderStatus::Fulfilled, 'fulfilled_at' => now()]);
            OrderStatusChanged::dispatch($order);

            return $order;
        });
    }

    /** Not shipped yet, so the units are still on our shelf: put them back. */
    public function cancel(Order $order, User $user): Order
    {
        return DB::transaction(function () use ($order, $user) {
            $order = $this->lockAndCheck($order, fn (OrderStatus $s) => $s->canCancel(), 'Only orders that haven\'t shipped can be cancelled. Refund it instead.');

            $this->returnStock($order, $user, 'Order cancelled');
            $order->update(['status' => OrderStatus::Cancelled, 'cancelled_at' => now()]);
            OrderStatusChanged::dispatch($order);

            return $order;
        });
    }

    /**
     * The customer sent it back. $restock = false when the goods can't be sold
     * again (damaged): the money is refunded but no stock comes back.
     */
    public function refund(Order $order, User $user, bool $restock = true): Order
    {
        return DB::transaction(function () use ($order, $user, $restock) {
            $order = $this->lockAndCheck($order, fn (OrderStatus $s) => $s->canRefund(), 'Only fulfilled orders can be refunded. Cancel it instead.');

            // Returns are accepted for 30 days after shipping (Order::REFUND_WINDOW_DAYS)
            if (! $order->isWithinRefundWindow()) {
                throw ValidationException::withMessages([
                    'status' => 'The '.Order::REFUND_WINDOW_DAYS.'-day refund window closed on '
                        .$order->refundableUntil()?->toFormattedDateString().'.',
                ]);
            }

            if ($restock) {
                $this->returnStock($order, $user, 'Order refunded');
            }
            $order->update(['status' => OrderStatus::Refunded, 'refunded_at' => now()]);
            OrderStatusChanged::dispatch($order);

            return $order;
        });
    }

    /**
     * Re-reads the order with a row lock (inside the caller's transaction), then
     * checks its status. Two clicks on "Cancel" can't both return the stock:
     * the second one waits, then sees "cancelled" and stops.
     */
    private function lockAndCheck(Order $order, callable $allowed, string $message): Order
    {
        $order = Order::query()->lockForUpdate()->findOrFail($order->id);

        if (! $allowed($order->status)) {
            throw ValidationException::withMessages(['status' => $message]);
        }

        return $order;
    }

    private function returnStock(Order $order, User $user, string $note): void
    {
        $items = $order->items()->get();

        $this->inventory->recordMany(
            $order->warehouse_id,
            $items->mapWithKeys(fn ($item) => [$item->product_id => $item->quantity])->all(),
            MovementType::Return,
            $user,
            $order,
            $note,
            $items->mapWithKeys(fn ($item) => [$item->product_id => (string) $item->unit_cost])->all(),
        );
    }
}
