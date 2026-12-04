<?php

namespace App\Http\Controllers;

use App\Http\Requests\ReportRequest;
use App\Services\DailyStatsRollup;
use Illuminate\Http\JsonResponse;

/**
 * GET /api/analytics?days=30&warehouse_id=
 * The deeper view: sales by channel and category, and every product's numbers.
 */
class AnalyticsController extends Controller
{
    public function __invoke(ReportRequest $request, DailyStatsRollup $rollup): JsonResponse
    {
        $rollup->refreshToday();
        $analytics = $request->analytics();

        return response()->json(['data' => [
            'period' => $request->periodSummary(),
            'kpis' => $analytics->kpis(),
            'channels' => $analytics->channels(),
            'categories' => $analytics->categories(),
            'products' => $analytics->products(),
        ]]);
    }
}
