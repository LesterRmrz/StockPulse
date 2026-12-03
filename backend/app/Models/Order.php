<?php

namespace App\Models;

use App\Enums\OrderStatus;
use App\Enums\SalesChannel;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

#[Fillable([
    'order_number', 'customer_id', 'warehouse_id', 'user_id', 'channel', 'status',
    'subtotal', 'shipping_fee', 'total', 'placed_at', 'fulfilled_at', 'cancelled_at', 'refunded_at',
])]
class Order extends Model
{
    /** How long after shipping a customer can still get a refund. */
    public const REFUND_WINDOW_DAYS = 30;

    protected function casts(): array
    {
        return [
            'channel' => SalesChannel::class,
            'status' => OrderStatus::class,
            'subtotal' => 'decimal:2',
            'shipping_fee' => 'decimal:2',
            'total' => 'decimal:2',
            'placed_at' => 'datetime',
            'fulfilled_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'refunded_at' => 'datetime',
        ];
    }

    /**
     * The last moment a refund is allowed: 30 days after the order shipped.
     * Null while it hasn't shipped (before that, it's a cancel, not a refund).
     */
    public function refundableUntil(): ?CarbonInterface
    {
        return $this->fulfilled_at?->copy()->addDays(self::REFUND_WINDOW_DAYS);
    }

    public function isWithinRefundWindow(): bool
    {
        return $this->refundableUntil()?->isFuture() ?? false;
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /** Who placed it. Null for the seeded history. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function stockMovements(): MorphMany
    {
        return $this->morphMany(StockMovement::class, 'reference');
    }
}
