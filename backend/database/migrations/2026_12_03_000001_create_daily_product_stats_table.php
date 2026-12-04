<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per day, per product, per warehouse: what sold and what was left.
 * Filled by DailyStatsRollup (nightly, plus "today" on demand), so the
 * dashboard reads a few thousand small rows instead of scanning every order
 * and ledger row on each page load.
 *
 * It's derived data: delete it and `php artisan stats:rollup --days=90`
 * rebuilds it from orders and stock_movements.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('daily_product_stats', function (Blueprint $table) {
            $table->id();
            // A calendar day in the reporting timezone (config stockpulse.timezone), not UTC
            $table->date('date');
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('warehouse_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('units_sold')->default(0);
            $table->decimal('revenue', 12, 2)->default(0);   // item sales, without shipping
            $table->decimal('cogs', 12, 2)->default(0);      // cost of the goods sold, at the cost copied onto the order
            $table->unsignedInteger('closing_qty')->default(0);   // stock at the end of the day
            $table->decimal('closing_value', 12, 2)->default(0);  // closing_qty x cost price
            $table->timestamps();

            $table->unique(['date', 'product_id', 'warehouse_id']);
            // "Per product over a date range" (top sellers, product table)
            $table->index(['product_id', 'date']);
            // "Per warehouse over a date range" (the warehouse filter)
            $table->index(['warehouse_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_product_stats');
    }
};
