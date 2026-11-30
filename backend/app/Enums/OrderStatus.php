<?php

namespace App\Enums;

/**
 * pending -> paid -> fulfilled -> refunded
 *     \_______\___ cancelled
 *
 * Stock leaves the shelf when the order is *placed* (docs/PLAN.md, rule 2), so
 * cancelling and refunding are the two ways it can come back.
 */
enum OrderStatus: string
{
    case Pending = 'pending';
    case Paid = 'paid';
    case Fulfilled = 'fulfilled';
    case Cancelled = 'cancelled';
    case Refunded = 'refunded';

    public function canMarkPaid(): bool
    {
        return $this === self::Pending;
    }

    /** Only paid orders are packed and shipped. */
    public function canFulfil(): bool
    {
        return $this === self::Paid;
    }

    /** Before it ships. After that, it's a refund. */
    public function canCancel(): bool
    {
        return in_array($this, [self::Pending, self::Paid], true);
    }

    public function canRefund(): bool
    {
        return $this === self::Fulfilled;
    }
}
