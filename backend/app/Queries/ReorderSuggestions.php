<?php

namespace App\Queries;

use App\Enums\PurchaseOrderStatus;
use App\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * "What should we buy?" Low-stock detection for the Purchase orders page.
 *
 * A stock row is suggested when:
 *   - it's at or below its reorder point (the same rule as "Needs reordering"),
 *   - it has a reorder quantity (how many to buy) and the product a default supplier,
 *   - the product is active and not deleted (inactive = we stopped selling it),
 *   - and no open purchase order (draft, ordered, partly received) already
 *     covers that product for that warehouse, so it isn't ordered twice.
 *
 * The rows are grouped per supplier and warehouse, because one purchase order
 * goes to one supplier and is delivered to one warehouse.
 */
class ReorderSuggestions
{
    /**
     * @return Collection<int, array{supplier: array, warehouse: array, lines: array, total: string}>
     */
    public function get(?int $warehouseId = null): Collection
    {
        $rows = DB::table('stock_levels as sl')
            ->join('products as p', 'p.id', '=', 'sl.product_id')
            ->join('suppliers as s', 's.id', '=', 'p.default_supplier_id')
            ->join('warehouses as w', 'w.id', '=', 'sl.warehouse_id')
            ->whereNull('p.deleted_at')
            ->where('p.is_active', true)
            ->where('w.is_active', true)
            ->whereColumn('sl.quantity', '<=', 'sl.reorder_point')
            ->where('sl.reorder_qty', '>', 0)
            ->when($warehouseId, fn ($q) => $q->where('sl.warehouse_id', $warehouseId))
            // "NOT EXISTS (an open PO line for this product, delivered to this warehouse)"
            ->whereNotExists(fn ($q) => $q
                ->select(DB::raw(1))
                ->from('purchase_order_items as poi')
                ->join('purchase_orders as po', 'po.id', '=', 'poi.purchase_order_id')
                ->whereColumn('poi.product_id', 'sl.product_id')
                ->whereColumn('po.warehouse_id', 'sl.warehouse_id')
                ->whereIn('po.status', PurchaseOrderStatus::openValues()))
            ->orderBy('s.name')
            ->orderBy('w.code')
            ->orderByRaw('sl.quantity / GREATEST(sl.reorder_point, 1)') // most urgent first
            ->get([
                's.id as supplier_id', 's.name as supplier_name', 's.lead_time_days',
                'w.id as warehouse_id', 'w.code as warehouse_code',
                'p.id as product_id', 'p.sku', 'p.name', 'p.cost_price',
                'sl.quantity', 'sl.reorder_point', 'sl.reorder_qty',
            ]);

        return $rows
            ->groupBy(fn ($row) => "{$row->supplier_id}:{$row->warehouse_id}")
            ->map(function (Collection $lines) {
                $first = $lines->first();

                return [
                    'supplier' => ['id' => $first->supplier_id, 'name' => $first->supplier_name, 'lead_time_days' => $first->lead_time_days],
                    'warehouse' => ['id' => $first->warehouse_id, 'code' => $first->warehouse_code],
                    'lines' => $lines->map(fn ($row) => [
                        'product' => ['id' => $row->product_id, 'sku' => $row->sku, 'name' => $row->name],
                        'quantity' => (int) $row->quantity,
                        'reorder_point' => (int) $row->reorder_point,
                        'suggested_quantity' => (int) $row->reorder_qty,
                        'unit_cost' => $row->cost_price,
                    ])->values()->all(),
                    'total' => Money::fromCents($lines->sum(fn ($row) => Money::toCents($row->cost_price) * $row->reorder_qty)),
                ];
            })
            ->values();
    }
}
