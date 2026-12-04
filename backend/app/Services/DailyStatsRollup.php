<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Support\Money;
use App\Support\ReportPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Fills daily_product_stats from orders and the stock ledger.
 *
 * For each day (in the shop's timezone) and each product + warehouse:
 *   units_sold, revenue, cogs   from order_items of orders PLACED that day,
 *                               leaving out cancelled and refunded orders
 *   closing_qty, closing_value  the stock at the end of that day, from the ledger
 *
 * Re-running a day replaces its rows (delete + insert in one transaction), so
 * it's safe to run as often as needed. That's how refunds are handled: the
 * nightly run recomputes the last 35 days, so a refund on day 20 updates the
 * day the order was placed.
 */
class DailyStatsRollup
{
    /** Rebuild every day in the period. Returns the number of days written. */
    public function rollup(ReportPeriod $period): int
    {
        $levels = DB::table('stock_levels')->get(['product_id', 'warehouse_id']);
        $costs = DB::table('products')->pluck('cost_price', 'id'); // soft-deleted ones too

        // Stock at the start of the first day = everything the ledger recorded before it
        $running = $this->netChanges(null, $period->startUtc());

        foreach ($period->dates() as $date) {
            $midnight = CarbonImmutable::parse($date, ReportPeriod::timezone());
            $day = new ReportPeriod($midnight, $midnight);

            // Walk forward one day at a time: closing stock = opening + that day's movements
            foreach ($this->netChanges($day->startUtc(), $day->endUtc()) as $key => $change) {
                $running[$key] = ($running[$key] ?? 0) + $change;
            }

            $sales = $this->sales($day);
            $now = now();

            $rows = $levels->map(function ($level) use ($date, $running, $sales, $costs, $now) {
                $key = $level->product_id.':'.$level->warehouse_id;
                $sold = $sales[$key] ?? null;
                $closing = max(0, (int) ($running[$key] ?? 0));

                return [
                    'date' => $date,
                    'product_id' => $level->product_id,
                    'warehouse_id' => $level->warehouse_id,
                    'units_sold' => (int) ($sold->units ?? 0),
                    'revenue' => $sold->revenue ?? '0.00',
                    'cogs' => $sold->cogs ?? '0.00',
                    'closing_qty' => $closing,
                    'closing_value' => Money::fromCents(Money::toCents((string) ($costs[$level->product_id] ?? '0')) * $closing),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            });

            DB::transaction(function () use ($date, $rows) {
                DB::table('daily_product_stats')->where('date', $date)->delete();
                foreach ($rows->chunk(500) as $chunk) {
                    DB::table('daily_product_stats')->insert($chunk->values()->all());
                }
            });
        }

        return $period->days();
    }

    /**
     * Keep today's rows current while the shop is open. Called by the report
     * endpoints; does the work at most once every few seconds, however many
     * people (or live refreshes) ask.
     */
    public function refreshToday(): void
    {
        // Cache::add only succeeds if the key doesn't exist yet: the first caller
        // in each window does the work, the others skip it.
        if (Cache::add('stats.today.refreshed', true, config('stockpulse.stats.today_refresh_seconds'))) {
            $this->rollup(ReportPeriod::lastDays(1));
        }
    }

    /**
     * Sum of ledger changes per "product:warehouse" between two moments.
     *
     * @return array<string, int>
     */
    private function netChanges($fromUtc, $toUtc): array
    {
        return DB::table('stock_movements')
            ->when($fromUtc, fn ($q) => $q->where('created_at', '>=', $fromUtc))
            ->where('created_at', '<', $toUtc)
            ->groupBy('product_id', 'warehouse_id')
            ->selectRaw('product_id, warehouse_id, SUM(quantity_change) AS total')
            ->get()
            ->mapWithKeys(fn ($row) => [$row->product_id.':'.$row->warehouse_id => (int) $row->total])
            ->all();
    }

    /** units, revenue and cogs per "product:warehouse" for orders placed that day. */
    private function sales(ReportPeriod $day): array
    {
        return DB::table('order_items as oi')
            ->join('orders as o', 'o.id', '=', 'oi.order_id')
            ->where('o.placed_at', '>=', $day->startUtc())
            ->where('o.placed_at', '<', $day->endUtc())
            ->whereNotIn('o.status', [OrderStatus::Cancelled->value, OrderStatus::Refunded->value])
            ->groupBy('oi.product_id', 'o.warehouse_id')
            ->selectRaw('oi.product_id, o.warehouse_id, SUM(oi.quantity) AS units, SUM(oi.line_total) AS revenue, SUM(oi.unit_cost * oi.quantity) AS cogs')
            ->get()
            ->keyBy(fn ($row) => $row->product_id.':'.$row->warehouse_id)
            ->all();
    }
}
