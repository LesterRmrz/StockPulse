<?php

namespace App\Http\Controllers;

use App\Http\Requests\ReportRequest;
use App\Services\DailyStatsRollup;
use Illuminate\Http\JsonResponse;

/**
 * GET /api/dashboard?days=30&warehouse_id=
 * Everything the Dashboard shows, in one request.
 */
class DashboardController extends Controller
{
    public function __invoke(ReportRequest $request, DailyStatsRollup $rollup): JsonResponse
    {
        // Yesterday and earlier come from the nightly rollup; bring today up to date
        $rollup->refreshToday();
        $analytics = $request->analytics();

        return response()->json(['data' => [
            'period' => $request->periodSummary(),
            'kpis' => $analytics->kpis(),
            'trend' => $analytics->trend(),
            'top_products' => $analytics->topProducts(),
            'stock_by_warehouse' => $analytics->stockByWarehouse(),
            'running_out' => $analytics->runningOut(),
        ]]);
    }
}
