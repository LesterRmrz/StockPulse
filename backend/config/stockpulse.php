<?php

/*
 * StockPulse-specific settings. Read with config('stockpulse.seed.history_days') etc.
 */
return [

    'seed' => [
        // How many days of past orders the demo seeder generates.
        'history_days' => (int) env('SEED_HISTORY_DAYS', 90),

        // Orders per day at the start and end of the history (sales grow over time).
        'orders_per_day_start' => (int) env('SEED_ORDERS_PER_DAY_START', 110),
        'orders_per_day_end' => (int) env('SEED_ORDERS_PER_DAY_END', 190),

        'customers' => (int) env('SEED_CUSTOMERS', 500),

        // Same seed = same demo data every time, which makes bugs reproducible.
        'random_seed' => (int) env('SEED_RANDOM_SEED', 2026),

        // Password for the seeded accounts. Change it before deploying anywhere public.
        'password' => env('SEED_USER_PASSWORD', 'password'),
    ],

    // Where the shop is. The database stores UTC; analytics cut days at midnight
    // in this timezone, so "today" and "last 7 days" match the shop's own calendar.
    'timezone' => env('REPORT_TIMEZONE', 'Asia/Manila'),

    // Analytics (M5): app/Services/DailyStatsRollup.php
    'stats' => [
        // The nightly rollup recomputes this many past days, not just yesterday:
        // a refund (allowed for 30 days) changes the day its order was placed.
        'recompute_days' => 35,

        // Today's rows are recomputed when a report is opened, at most this often.
        'today_refresh_seconds' => 5,
    ],

    // The order simulator (M4): app/Services/OrderSimulator.php
    'simulator' => [
        // It switches itself off after this long, so it never runs all night by accident.
        'max_minutes' => (int) env('SIMULATOR_MAX_MINUTES', 30),

        // Percentage of orders placed as "pending" (paying later by bank transfer).
        'pending_percent' => 8,

        // Its paid orders are shipped (fulfilled) after this many seconds...
        'ship_after_seconds' => 60,

        // ...and pending ones are settled (paid, or cancelled) after this many.
        'pay_within_seconds' => 120,
    ],

];
