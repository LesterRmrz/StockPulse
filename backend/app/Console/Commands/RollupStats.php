<?php

namespace App\Console\Commands;

use App\Services\DailyStatsRollup;
use App\Support\ReportPeriod;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 *   php artisan stats:rollup             recompute the last 35 days (what the nightly job runs)
 *   php artisan stats:rollup --days=90   rebuild the whole demo history
 */
#[Signature('stats:rollup {--days= : How many days back, today included (default: stockpulse.stats.recompute_days)}')]
#[Description('Rebuild daily_product_stats (sales, profit and closing stock per day) from orders and the ledger')]
class RollupStats extends Command
{
    public function handle(DailyStatsRollup $rollup): int
    {
        $days = (int) ($this->option('days') ?: config('stockpulse.stats.recompute_days'));
        $period = ReportPeriod::lastDays(max(1, $days));

        $started = microtime(true);
        $rollup->rollup($period);

        $this->components->info(sprintf(
            'Rolled up %d days (%s to %s) in %.1fs.',
            $period->days(),
            $period->from->toDateString(),
            $period->to->toDateString(),
            microtime(true) - $started,
        ));

        return self::SUCCESS;
    }
}
