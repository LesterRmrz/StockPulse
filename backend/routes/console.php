<?php

use App\Jobs\SimulatorTick;
use App\Services\OrderSimulator;
use Illuminate\Support\Facades\Schedule;

/*
 * Scheduled tasks. The scheduler container runs `php artisan schedule:work`,
 * which checks this list every second. See them with: php artisan schedule:list
 */

// Analytics (M5): every night, rebuild the last 35 days of daily_product_stats.
// 00:15 in the shop's timezone, just after its day ends. Not only yesterday:
// a refund can change a day up to 30 days back. withoutOverlapping: if a run is
// still going (it never should be), the next one waits instead of doubling up.
Schedule::command('stats:rollup')
    ->dailyAt('00:15')
    ->timezone(config('stockpulse.timezone'))
    ->withoutOverlapping();

// While the simulator is on: queue one tick per second (a queue worker runs it).
// when() is checked each second, so turning it off stops the ticks right away.
Schedule::job(new SimulatorTick)
    ->everySecond()
    ->when(fn () => app(OrderSimulator::class)->isSwitchedOn());
