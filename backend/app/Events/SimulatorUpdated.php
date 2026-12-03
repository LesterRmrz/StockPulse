<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * The simulator was started, stopped or changed speed. Every open Simulator
 * page updates its controls, not only the one where the button was clicked.
 */
class SimulatorUpdated implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets;

    /** @param  array<string, mixed>  $status  OrderSimulator::status() */
    public function __construct(public array $status) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('dashboard')];
    }

    public function broadcastAs(): string
    {
        return 'simulator.updated';
    }

    public function broadcastWith(): array
    {
        return $this->status;
    }
}
