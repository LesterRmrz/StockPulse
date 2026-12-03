<?php

use App\Jobs\SimulatorTick;
use App\Services\OrderSimulator;
use Illuminate\Support\Facades\Schedule;

/*
 * Scheduled tasks. The scheduler container runs `php artisan schedule:work`,
 * which checks this list every second. See them with: php artisan schedule:list
 */

// While the simulator is on: queue one tick per second (a queue worker runs it).
// when() is checked each second, so turning it off stops the ticks right away.
Schedule::job(new SimulatorTick)
    ->everySecond()
    ->when(fn () => app(OrderSimulator::class)->isSwitchedOn());
