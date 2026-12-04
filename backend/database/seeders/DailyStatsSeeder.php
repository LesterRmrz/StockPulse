<?php

namespace Database\Seeders;

use App\Services\DailyStatsRollup;
use App\Support\ReportPeriod;
use Illuminate\Database\Seeder;

/**
 * Builds daily_product_stats for the whole seeded history, so the dashboard
 * has 90 days of charts right after `migrate:fresh --seed`. It runs the same
 * rollup the nightly job uses; nothing here is invented.
 */
class DailyStatsSeeder extends Seeder
{
    public function run(DailyStatsRollup $rollup): void
    {
        // +1: the history starts at midnight UTC, which is already 08:00 in Manila,
        // so the first local day begins the evening before.
        $days = config('stockpulse.seed.history_days') + 1;

        $rollup->rollup(ReportPeriod::lastDays($days));

        $this->command?->info("Daily stats: {$days} days rolled up.");
    }
}
