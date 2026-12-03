<?php

namespace App\Http\Controllers;

use App\Enums\SimulatorSpeed;
use App\Services\OrderSimulator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * GET /api/simulator   status (everyone)
 * PUT /api/simulator   {running, speed}: start, stop or change speed (admins and managers)
 *
 * Not a model, so there's no policy class: the "control-simulator" gate in
 * AppServiceProvider decides who may change it.
 */
class SimulatorController extends Controller
{
    public function __construct(private readonly OrderSimulator $simulator) {}

    public function show(): JsonResponse
    {
        return response()->json(['data' => $this->simulator->status()]);
    }

    public function update(Request $request): JsonResponse
    {
        Gate::authorize('control-simulator');

        $data = $request->validate([
            'running' => ['required', 'boolean'],
            'speed' => ['required_if:running,true', Rule::enum(SimulatorSpeed::class)],
        ]);

        $status = $data['running']
            ? $this->simulator->start(SimulatorSpeed::from($data['speed']))
            : $this->simulator->stop();

        return response()->json(['data' => $status]);
    }
}
