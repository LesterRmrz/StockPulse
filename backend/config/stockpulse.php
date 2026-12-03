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
