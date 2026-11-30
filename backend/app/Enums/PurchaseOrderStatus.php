<?php

namespace App\Enums;

/**
 * draft -> ordered -> partially_received -> received
 *   \________\__ cancelled (only while nothing has been received)
 */
enum PurchaseOrderStatus: string
{
    case Draft = 'draft';
    case Ordered = 'ordered';
    case PartiallyReceived = 'partially_received';
    case Received = 'received';
    case Cancelled = 'cancelled';

    /** Sent to the supplier and still waiting for (some of) the goods. */
    public function canReceive(): bool
    {
        return in_array($this, [self::Ordered, self::PartiallyReceived], true);
    }

    /** Once stock has arrived, the ledger already has receipts for it: no cancelling. */
    public function canCancel(): bool
    {
        return in_array($this, [self::Draft, self::Ordered], true);
    }

    /** Not finished yet: a draft or goods still on the way. */
    public function isOpen(): bool
    {
        return in_array($this, [self::Draft, self::Ordered, self::PartiallyReceived], true);
    }

    /** @return string[] */
    public static function openValues(): array
    {
        return array_map(fn (self $status) => $status->value, array_filter(self::cases(), fn (self $status) => $status->isOpen()));
    }
}
