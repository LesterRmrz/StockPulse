<?php

namespace App\Enums;

enum SalesChannel: string
{
    case Web = 'web';
    case Marketplace = 'marketplace';
    case Pos = 'pos';

    /**
     * Shipping charged on top of the items. In one place so the seeded history
     * and new orders follow the same rule.
     */
    public function shippingFeeCents(int $subtotalCents): int
    {
        return match ($this) {
            self::Web => $subtotalCents >= 5000 ? 0 : 499, // free from 50.00
            self::Marketplace => 299,
            self::Pos => 0, // bought in the shop: nothing to ship
        };
    }
}
