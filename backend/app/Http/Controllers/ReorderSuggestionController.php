<?php

namespace App\Http\Controllers;

use App\Models\PurchaseOrder;
use App\Queries\ReorderSuggestions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * GET /api/reorder-suggestions?warehouse_id=
 *
 * Low stock, grouped into ready-to-create purchase orders. Only those who can
 * create purchase orders need it.
 */
class ReorderSuggestionController extends Controller
{
    public function __invoke(Request $request, ReorderSuggestions $suggestions): JsonResponse
    {
        Gate::authorize('create', PurchaseOrder::class);

        $filters = $request->validate(['warehouse_id' => ['nullable', 'integer']]);

        return response()->json(['data' => $suggestions->get($filters['warehouse_id'] ?? null)]);
    }
}
