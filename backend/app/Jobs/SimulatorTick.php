<?php

namespace App\Jobs;

use App\Services\OrderSimulator;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * One second of simulated customers. The scheduler queues one every second
 * while the simulator is on (routes/console.php); a queue worker runs it.
 * With two workers, two ticks can run at once, so orders really compete for
 * the same stock rows.
 */
class SimulatorTick implements ShouldQueue
{
    use Queueable;

    /** A tick that fails is skipped, not retried: the next one is a second away. */
    public int $tries = 1;

    public function handle(OrderSimulator $simulator): void
    {
        $simulator->tick();
    }
}
