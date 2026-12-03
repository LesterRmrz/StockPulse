<?php

namespace App\Enums;

/** How fast the order simulator places orders. */
enum SimulatorSpeed: string
{
    case Slow = 'slow';
    case Normal = 'normal';
    case Fast = 'fast';

    public function ordersPerMinute(): int
    {
        return match ($this) {
            self::Slow => 6,
            self::Normal => 20,
            self::Fast => 60,
        };
    }
}
