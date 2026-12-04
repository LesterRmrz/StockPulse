<?php

namespace App\Queries;

use App\Enums\OrderStatus;
use App\Enums\StockStatus;
use App\Models\StockLevel;
use App\Support\Money;
use App\Support\ReportPeriod;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Every number on the Dashboard and Analytics pages, for one period and
 * (optionally) one warehouse.
 *
 * Sales, profit and stock history come from daily_product_stats (the rollup);
 * order counts and channels from the orders table, because the rollup is per
 * product, not per order. Both leave out cancelled and refunded orders, so
 * the numbers agree.
 *
 * Definitions:
 *   sales         item revenue (no shipping) of orders placed in the period
 *   gross profit  sales - cost of those goods (unit_cost copied at sale time)
 *   turnover      cost of goods sold / average stock value, scaled to a year:
 *                 "how many times a year the shelves empty and refill"
 *   days left     current stock / average units sold per day over the last 30 days
 */
class SalesAnalytics
{
    private const VELOCITY_DAYS = 30;

    public function __construct(
        private readonly ReportPeriod $period,
        private readonly ?int $warehouseId = null,
    ) {}

    /** The headline numbers, each with the previous period for comparison. */
    public function kpis(): array
    {
        $current = $this->totals($this->period);
        $previous = $this->totals($this->period->previous());
        $stock = $this->stockNow();

        return [
            'sales' => ['value' => $current['sales'], 'previous' => $previous['sales']],
            'gross_profit' => ['value' => $current['profit'], 'previous' => $previous['profit']],
            'margin' => ['value' => $current['margin'], 'previous' => $previous['margin']],
            'orders' => ['value' => $current['orders'], 'previous' => $previous['orders']],
            'average_order' => ['value' => $current['average_order'], 'previous' => $previous['average_order']],
            'units' => ['value' => $current['units'], 'previous' => $previous['units']],
            'stock_value' => ['value' => $stock['value']],
            'turnover' => ['value' => $this->turnover()],
            'needs_attention' => $stock['attention'],
        ];
    }

    /** Sales and profit per day, every day of the period (0 for days without sales). */
    public function trend(): array
    {
        $byDate = $this->stats($this->period)
            ->groupBy('date')
            ->selectRaw('date, SUM(revenue) AS sales, SUM(cogs) AS cogs, SUM(units_sold) AS units')
            ->get()
            ->keyBy(fn ($row) => (string) $row->date);

        return $this->period->dates()->map(function (string $date) use ($byDate) {
            $row = $byDate[$date] ?? null;

            return [
                'date' => $date,
                'sales' => $row->sales ?? '0.00',
                'profit' => $row ? Money::fromCents(Money::toCents($row->sales) - Money::toCents($row->cogs)) : '0.00',
                'units' => (int) ($row->units ?? 0),
            ];
        })->all();
    }

    /** The best sellers by sales in the period. */
    public function topProducts(int $limit = 8): array
    {
        return $this->stats($this->period, 's')
            ->join('products as p', 'p.id', '=', 's.product_id')
            ->groupBy('s.product_id', 'p.sku', 'p.name')
            ->havingRaw('SUM(s.units_sold) > 0')
            ->orderByDesc('sales')
            ->limit($limit)
            ->selectRaw('s.product_id AS id, p.sku, p.name, SUM(s.units_sold) AS units, SUM(s.revenue) AS sales, SUM(s.cogs) AS cogs')
            ->get()
            ->map(fn ($row) => [
                'id' => $row->id,
                'sku' => $row->sku,
                'name' => $row->name,
                'units' => (int) $row->units,
                'sales' => $row->sales,
                'gross_profit' => Money::fromCents(Money::toCents($row->sales) - Money::toCents($row->cogs)),
            ])
            ->all();
    }

    /** Current stock value per warehouse, at cost price. */
    public function stockByWarehouse(): array
    {
        return DB::table('stock_levels as sl')
            ->join('products as p', 'p.id', '=', 'sl.product_id')
            ->join('warehouses as w', 'w.id', '=', 'sl.warehouse_id')
            ->where('w.is_active', true)
            ->when($this->warehouseId, fn ($q) => $q->where('sl.warehouse_id', $this->warehouseId))
            ->groupBy('w.id', 'w.code', 'w.name')
            ->orderByDesc('value')
            ->selectRaw('w.id, w.code, w.name, SUM(sl.quantity) AS units, SUM(sl.quantity * p.cost_price) AS value')
            ->get()
            ->map(fn ($row) => ['id' => $row->id, 'code' => $row->code, 'name' => $row->name, 'units' => (int) $row->units, 'value' => Money::fromCents(Money::toCents((string) $row->value))])
            ->all();
    }

    /**
     * Stock rows that will run out next, at the recent selling speed. Only
     * rows still on the shelf (already-empty ones are in "needs reordering")
     * of active products that sold in the last 30 days (no speed, no estimate).
     */
    public function runningOut(int $limit = 8): array
    {
        return collect($this->stockWithVelocity())
            ->filter(fn ($row) => $row['per_day'] > 0 && $row['quantity'] > 0)
            ->sortBy([['days_left', 'asc'], ['per_day', 'desc']])
            ->take($limit)
            ->values()
            ->all();
    }

    /** Orders and sales per channel (web, marketplace, in store). */
    public function channels(): array
    {
        return $this->orders($this->period)
            ->groupBy('channel')
            ->orderByDesc('sales')
            ->selectRaw('channel, COUNT(*) AS orders, SUM(subtotal) AS sales')
            ->get()
            ->map(fn ($row) => ['channel' => $row->channel, 'orders' => (int) $row->orders, 'sales' => $row->sales])
            ->all();
    }

    /** Sales and profit per top-level category (subcategories count toward their parent). */
    public function categories(): array
    {
        return $this->stats($this->period, 's')
            ->join('products as p', 'p.id', '=', 's.product_id')
            ->join('categories as c', 'c.id', '=', 'p.category_id')
            ->leftJoin('categories as parent', 'parent.id', '=', 'c.parent_id')
            ->groupByRaw('COALESCE(parent.id, c.id), COALESCE(parent.name, c.name)')
            ->havingRaw('SUM(s.units_sold) > 0')
            ->orderByDesc('sales')
            ->selectRaw('COALESCE(parent.id, c.id) AS id, COALESCE(parent.name, c.name) AS name, SUM(s.units_sold) AS units, SUM(s.revenue) AS sales, SUM(s.cogs) AS cogs')
            ->get()
            ->map(fn ($row) => [
                'id' => $row->id,
                'name' => $row->name,
                'units' => (int) $row->units,
                'sales' => $row->sales,
                'gross_profit' => Money::fromCents(Money::toCents($row->sales) - Money::toCents($row->cogs)),
            ])
            ->all();
    }

    /**
     * One row per product: what it sold in the period, its stock now, how fast
     * it sells and how long the stock lasts. The Analytics table and its CSV.
     */
    public function products(): array
    {
        $sold = $this->stats($this->period)
            ->groupBy('product_id')
            ->selectRaw('product_id, SUM(units_sold) AS units, SUM(revenue) AS sales, SUM(cogs) AS cogs, SUM(closing_value) AS value_days')
            ->get()
            ->keyBy('product_id');
        $days = $this->period->days();

        // Per product, summed over the warehouses in scope
        $stock = collect($this->stockWithVelocity())->groupBy('product.id');

        return DB::table('products as p')
            ->whereNull('p.deleted_at')
            ->orderBy('p.name')
            ->get(['p.id', 'p.sku', 'p.name', 'p.is_active'])
            ->map(function ($product) use ($sold, $stock, $days) {
                $row = $sold[$product->id] ?? null;
                $levels = $stock[$product->id] ?? collect();
                $quantity = (int) $levels->sum('quantity');
                $perDay = round((float) $levels->sum('per_day'), 2);
                $cogsCents = $row ? Money::toCents($row->cogs) : 0;
                // Average stock value over the period = (sum of daily closing values) / days
                $averageValueCents = $row ? Money::toCents($row->value_days) / $days : 0;

                return [
                    'id' => $product->id,
                    'sku' => $product->sku,
                    'name' => $product->name,
                    'is_active' => (bool) $product->is_active,
                    'units' => (int) ($row->units ?? 0),
                    'sales' => $row->sales ?? '0.00',
                    'gross_profit' => Money::fromCents(($row ? Money::toCents($row->sales) : 0) - $cogsCents),
                    'stock' => $quantity,
                    'per_day' => $perDay,
                    'days_left' => $perDay > 0 ? (int) floor($quantity / $perDay) : null,
                    'turnover' => $averageValueCents > 0 ? round($cogsCents / $averageValueCents * 365 / $days, 1) : null,
                ];
            })
            ->all();
    }

    // ------------------------------------------------------------------ helpers

    /** daily_product_stats for a period, filtered to the warehouse if one is chosen. */
    private function stats(ReportPeriod $period, string $alias = ''): Builder
    {
        $prefix = $alias ? "{$alias}." : '';

        return DB::table('daily_product_stats'.($alias ? " as {$alias}" : ''))
            ->whereBetween($prefix.'date', [$period->from->toDateString(), $period->to->toDateString()])
            ->when($this->warehouseId, fn ($q) => $q->where($prefix.'warehouse_id', $this->warehouseId));
    }

    /** Orders that count as sales: placed in the period, not cancelled or refunded. */
    private function orders(ReportPeriod $period): Builder
    {
        return DB::table('orders')
            ->where('placed_at', '>=', $period->startUtc())
            ->where('placed_at', '<', $period->endUtc())
            ->whereNotIn('status', [OrderStatus::Cancelled->value, OrderStatus::Refunded->value])
            ->when($this->warehouseId, fn ($q) => $q->where('warehouse_id', $this->warehouseId));
    }

    private function totals(ReportPeriod $period): array
    {
        $stats = $this->stats($period)->selectRaw('COALESCE(SUM(revenue), 0) AS sales, COALESCE(SUM(cogs), 0) AS cogs, COALESCE(SUM(units_sold), 0) AS units')->first();
        $orders = $this->orders($period)->count();

        $salesCents = Money::toCents((string) $stats->sales);
        $profitCents = $salesCents - Money::toCents((string) $stats->cogs);

        return [
            'sales' => Money::fromCents($salesCents),
            'profit' => Money::fromCents($profitCents),
            'margin' => $salesCents > 0 ? round($profitCents / $salesCents * 100, 1) : null,
            'orders' => $orders,
            'average_order' => $orders > 0 ? Money::fromCents(intdiv($salesCents, $orders)) : null,
            'units' => (int) $stats->units,
        ];
    }

    /** Stock value now, and how many rows need reordering, by status. */
    private function stockNow(): array
    {
        // Only rows someone manages: active product, active warehouse, and a
        // reorder point set (0 = "we don't stock this here", not "out of stock").
        $scope = fn () => StockLevel::query()
            ->where('reorder_point', '>', 0)
            ->whereHas('product', fn ($q) => $q->where('is_active', true))
            ->whereHas('warehouse', fn ($q) => $q->where('is_active', true))
            ->when($this->warehouseId, fn ($q) => $q->where('warehouse_id', $this->warehouseId));

        $value = DB::table('stock_levels as sl')
            ->join('products as p', 'p.id', '=', 'sl.product_id')
            ->when($this->warehouseId, fn ($q) => $q->where('sl.warehouse_id', $this->warehouseId))
            ->selectRaw('COALESCE(SUM(sl.quantity * p.cost_price), 0) AS value')
            ->value('value');

        return [
            'value' => Money::fromCents(Money::toCents((string) $value)),
            'attention' => [
                'low' => $scope()->withStatus(StockStatus::Low)->count(),
                'critical' => $scope()->withStatus(StockStatus::Critical)->count(),
                'out' => $scope()->withStatus(StockStatus::Out)->count(),
            ],
        ];
    }

    /** Cost of goods sold / average stock value, scaled to a year. */
    private function turnover(): ?float
    {
        $row = $this->stats($this->period)->selectRaw('COALESCE(SUM(cogs), 0) AS cogs, COALESCE(SUM(closing_value), 0) AS value_days')->first();
        $days = $this->period->days();
        $averageValue = Money::toCents((string) $row->value_days) / $days;

        return $averageValue > 0 ? round(Money::toCents((string) $row->cogs) / $averageValue * 365 / $days, 1) : null;
    }

    /**
     * Every active stock row with its selling speed over the last 30 days
     * (whatever period is on screen: "days left" is about now).
     */
    private function stockWithVelocity(): array
    {
        $recent = ReportPeriod::lastDays(self::VELOCITY_DAYS);
        $sold = $this->stats($recent)
            ->groupBy('product_id', 'warehouse_id')
            ->selectRaw('product_id, warehouse_id, SUM(units_sold) AS units')
            ->get()
            ->keyBy(fn ($row) => $row->product_id.':'.$row->warehouse_id);

        return DB::table('stock_levels as sl')
            ->join('products as p', 'p.id', '=', 'sl.product_id')
            ->join('warehouses as w', 'w.id', '=', 'sl.warehouse_id')
            ->where('p.is_active', true)
            ->whereNull('p.deleted_at')
            ->where('w.is_active', true)
            ->when($this->warehouseId, fn ($q) => $q->where('sl.warehouse_id', $this->warehouseId))
            ->get(['sl.product_id', 'sl.warehouse_id', 'sl.quantity', 'sl.reorder_point', 'p.sku', 'p.name', 'w.code'])
            ->map(function ($level) use ($sold) {
                $units = (int) ($sold[$level->product_id.':'.$level->warehouse_id]->units ?? 0);
                $perDay = $units / self::VELOCITY_DAYS;

                return [
                    'product' => ['id' => $level->product_id, 'sku' => $level->sku, 'name' => $level->name],
                    'warehouse' => ['id' => $level->warehouse_id, 'code' => $level->code],
                    'quantity' => (int) $level->quantity,
                    'status' => StockStatus::for((int) $level->quantity, (int) $level->reorder_point)->value,
                    'per_day' => round($perDay, 2),
                    'days_left' => $perDay > 0 ? (int) floor($level->quantity / $perDay) : null,
                ];
            })
            ->all();
    }
}
