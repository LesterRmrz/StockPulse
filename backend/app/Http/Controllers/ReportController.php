<?php

namespace App\Http\Controllers;

use App\Http\Requests\ReportRequest;
use App\Services\DailyStatsRollup;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * CSV downloads, for spreadsheets. Same filters as the Analytics page.
 *
 *   GET /api/reports/sales.csv     one row per day, product and warehouse that sold something
 *   GET /api/reports/products.csv  the Analytics product table
 *
 * Streamed: rows are written to the browser as they're read, so a 90-day
 * export never has to fit in memory at once.
 */
class ReportController extends Controller
{
    public function sales(ReportRequest $request, DailyStatsRollup $rollup): StreamedResponse
    {
        Gate::authorize('export-reports');
        $rollup->refreshToday();
        $period = $request->period();

        $rows = DB::table('daily_product_stats as s')
            ->join('products as p', 'p.id', '=', 's.product_id')
            ->join('warehouses as w', 'w.id', '=', 's.warehouse_id')
            ->whereBetween('s.date', [$period->from->toDateString(), $period->to->toDateString()])
            ->when($request->warehouseId(), fn ($q, $id) => $q->where('s.warehouse_id', $id))
            ->where('s.units_sold', '>', 0)
            ->orderBy('s.date')->orderBy('p.sku')->orderBy('w.code')
            ->select('s.date', 'p.sku', 'p.name', 'w.code', 's.units_sold', 's.revenue', 's.cogs');

        return $this->csv(
            "stockpulse-sales-{$period->from->toDateString()}-to-{$period->to->toDateString()}.csv",
            ['Date', 'SKU', 'Product', 'Warehouse', 'Units sold', 'Sales', 'Cost of goods', 'Gross profit'],
            function ($write) use ($rows) {
                // lazy(): reads 1,000 rows at a time instead of loading them all
                foreach ($rows->lazy(1000) as $row) {
                    $write([$row->date, $row->sku, $row->name, $row->code, $row->units_sold, $row->revenue, $row->cogs,
                        Money::fromCents(Money::toCents($row->revenue) - Money::toCents($row->cogs))]);
                }
            },
        );
    }

    public function products(ReportRequest $request, DailyStatsRollup $rollup): StreamedResponse
    {
        Gate::authorize('export-reports');
        $rollup->refreshToday();
        $period = $request->period();
        $products = $request->analytics()->products();

        return $this->csv(
            "stockpulse-products-{$period->from->toDateString()}-to-{$period->to->toDateString()}.csv",
            ['SKU', 'Product', 'Active', 'Units sold', 'Sales', 'Gross profit', 'Stock now', 'Sold per day (30 d)', 'Days of stock left', 'Turnover (per year)'],
            function ($write) use ($products) {
                foreach ($products as $p) {
                    $write([$p['sku'], $p['name'], $p['is_active'] ? 'yes' : 'no', $p['units'], $p['sales'], $p['gross_profit'],
                        $p['stock'], $p['per_day'], $p['days_left'] ?? '', $p['turnover'] ?? '']);
                }
            },
        );
    }

    /** @param  callable(callable(array): void): void  $body */
    private function csv(string $filename, array $header, callable $body): StreamedResponse
    {
        return response()->streamDownload(function () use ($header, $body) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // BOM: Excel then reads the file as UTF-8 (₱, accents)
            fputcsv($out, $header, escape: '');
            $body(function (array $row) use ($out) {
                fputcsv($out, array_map(fn ($value) => $this->safeCell($value), $row), escape: '');
            });
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * A product name like "=HYPERLINK(...)" would run as a formula when the file
     * is opened in Excel (CSV injection). A leading quote makes it plain text.
     * Numbers are left alone, so a loss like "-3.00" stays a number.
     */
    private function safeCell(mixed $value): mixed
    {
        return is_string($value) && $value !== '' && ! is_numeric($value)
            && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)
            ? "'".$value
            : $value;
    }
}
