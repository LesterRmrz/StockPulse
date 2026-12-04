# M5 walkthrough: Analytics

M5 turns three months of orders and stock movements into a **Dashboard** and an **Analytics** page: sales and
profit over time, best sellers, stock value, turnover, how long stock will last, sales by channel and category,
and CSV downloads. This document follows the data from the raw tables to the chart on screen. Read it next to the
code: each section links the files.

**What M5 gives you:**
- `daily_product_stats`: one row per day, product and warehouse, filled by a nightly rollup job.
- `GET /api/dashboard`, `GET /api/analytics` and two CSV exports, all with the same filters (7, 30 or 90 days;
  one warehouse or all).
- Dashboard (`/`) and Analytics (`/analytics`) pages with hand-drawn SVG charts, updating live as orders arrive.
- 14 new backend tests (130 in total).

---

## 1. Try it

After pulling this branch:

```bash
docker compose exec php php artisan migrate               # one new table: daily_product_stats
docker compose exec php php artisan stats:rollup --days=90   # summarise the history you already have
docker compose exec php php artisan test                  # 130 backend tests
```

`migrate:fresh --seed` does the rollup for you (`DailyStatsSeeder` runs after the history is created).

> **Why your charts may have a gap.** The seeder writes 90 days of history ending on the day you ran it. If you
> seeded a while ago, the days since then only have what you or the simulator did. A fresh seed gives a
> continuous line up to today. (M6's nightly demo reset does this automatically.)

Open http://localhost:5173 as **Manager**:

1. The **Dashboard** opens on the last 30 days: the sales figure, four tiles, the daily chart, best sellers, stock
   value per warehouse, what runs out next and the live feed.
2. Hover the chart (or tab to it and use ← →): a crosshair snaps to each day and shows sales, profit and units.
3. Switch to **Last 7 days** and pick a warehouse: every number on the page changes together.
4. Start the **Simulator** in another tab: the sales figure climbs without a reload.
5. **Analytics**: sales by channel and by category, then every product. Click a column header to sort; search by
   name or SKU.
6. Click **Daily sales CSV**: a spreadsheet of every day, product and warehouse that sold something.
7. Sign in as **Staff**: the pages are the same, but there are no export buttons.

---

## 2. The big picture

```
orders + order_items ─┐                                   ┌─▶ GET /api/dashboard ─▶ Dashboard page
                      ├─▶ DailyStatsRollup ─▶ daily_product_stats ─▶ SalesAnalytics ─┼─▶ GET /api/analytics ─▶ Analytics page
stock_movements ──────┘     (nightly, and                 └─▶ GET /api/reports/*.csv
                             "today" on demand)
```

Why a rollup table instead of querying orders directly? The dashboard asks the same questions all day: "sales per
day for 90 days", "stock value each day". From the raw tables, that's tens of thousands of order lines and ledger
rows per page view, and **closing stock per day can't be read from anywhere at all**: `stock_levels` only knows
*now*. The rollup answers each question once per day and stores it: about 450 small rows per day.

---

## 3. Whose "day"? The shop's timezone

Every timestamp in the database is UTC (`APP_TIMEZONE=UTC`). A shop in Manila thinks in Manila days, which start at
**16:00 UTC the day before**. If reports cut days at UTC midnight, an order at 00:30 Manila time would count toward
the previous day, and evening sales would land on tomorrow.

So M5 keeps storage in UTC and adds a **reporting timezone**, `config('stockpulse.timezone')` = `Asia/Manila`.
[`App\Support\ReportPeriod`](../backend/app/Support/ReportPeriod.php) is a range of whole local days that knows its
UTC edges:

```php
$period = ReportPeriod::lastDays(30);   // Nov 4 00:00 → Dec 3 (today), Manila time
$period->startUtc();                    // 2026-11-03 16:00:00 UTC  → compare with placed_at
$period->endUtc();                      // 2026-12-03 16:00:00 UTC  (first moment AFTER the period: use <)
$period->previous();                    // the 30 days before, for "vs previous period"
$period->dates();                       // ["2026-11-04", …, "2026-12-03"]
```

`AnalyticsTest::test_the_rollup_counts_sales_by_the_shops_own_day` places an order at 00:30 on March 9 in Manila
(16:30 UTC on March 8) and checks it counts on **March 9**. Switching the timezone to UTC makes six tests fail.

---

## 4. The rollup: `DailyStatsRollup`

[`app/Services/DailyStatsRollup.php`](../backend/app/Services/DailyStatsRollup.php). For each day, for each stock
row (product + warehouse):

| Column | From | Rule |
|---|---|---|
| `units_sold`, `revenue`, `cogs` | `order_items` of orders **placed** that day | Cancelled and refunded orders don't count. `cogs` uses the `unit_cost` copied onto the order (M3) |
| `closing_qty` | the ledger | Stock at the end of the day |
| `closing_value` | `closing_qty × cost_price` | For "average stock value" (turnover) |

**Closing stock without a query per row.** It walks forward through time:

```php
$running = $this->netChanges(null, $period->startUtc());    // everything before day 1 = opening stock

foreach ($period->dates() as $date) {
    foreach ($this->netChanges($day->startUtc(), $day->endUtc()) as $key => $change) {
        $running[$key] = ($running[$key] ?? 0) + $change;    // + that day's movements = closing stock
    }
    ...
}
```

Two grouped queries per day, whatever the number of products. This only works because of the M2 ledger rule:
`stock = SUM(quantity_change)`.

**Safe to re-run.** Each day is written as "delete that date's rows, insert the new ones" inside one transaction.
Running it twice gives the same result (`test_running_the_rollup_again_replaces_instead_of_adding`).

**Why the nightly job does 35 days, not 1.** A refund is allowed for 30 days (M3), and a refunded order stops
counting as a sale *on the day it was placed*. Recomputing the last 35 days each night picks that up
(`test_a_refund_after_the_night_is_picked_up_by_the_next_rollup`).

**Where it runs:**

| When | How |
|---|---|
| Every night at 00:15 Manila time | [`routes/console.php`](../backend/routes/console.php): `Schedule::command('stats:rollup')->dailyAt('00:15')->timezone(...)` (the M4 `scheduler` container runs it) |
| By hand | `php artisan stats:rollup --days=90` ([`RollupStats`](../backend/app/Console/Commands/RollupStats.php)) |
| After seeding | [`DailyStatsSeeder`](../backend/database/seeders/DailyStatsSeeder.php) |
| **Today, when a report is opened** | `refreshToday()`, at most every 5 seconds |

The last row makes the dashboard live. A nightly job alone would leave today empty until tomorrow, so every report
endpoint calls:

```php
public function refreshToday(): void
{
    if (Cache::add('stats.today.refreshed', true, config('stockpulse.stats.today_refresh_seconds'))) {
        $this->rollup(ReportPeriod::lastDays(1));
    }
}
```

`Cache::add` only succeeds when the key doesn't exist yet. The first request in each 5-second window recomputes
today (one day, about 50 ms); the others reuse it. Five open dashboards refreshing every 2 seconds cause one
recomputation every 5 seconds, not five every 2. `test_todays_numbers_refresh_at_most_every_few_seconds` proves
both halves.

---

## 5. The numbers: `SalesAnalytics`

[`app/Queries/SalesAnalytics.php`](../backend/app/Queries/SalesAnalytics.php) is a query class (the M2 pattern for
multi-table reports) built with a period and an optional warehouse. Each public method is one block of the page:

| Method | Gives | Source |
|---|---|---|
| `kpis()` | Sales, gross profit, margin, orders, average order, units, each with the previous period; stock value; turnover; needs-reordering counts | stats + `orders` + `stock_levels` |
| `trend()` | Sales, profit and units for **every** day (0 for days without sales, so the chart has no holes) | stats |
| `topProducts()` | Best sellers by sales | stats |
| `stockByWarehouse()` | Stock value now, at cost price | `stock_levels` |
| `runningOut()` | Stock still on the shelf that runs out soonest | `stock_levels` + 30 days of stats |
| `channels()` | Orders and sales per channel | `orders` (the stats are per product, not per order) |
| `categories()` | Sales and profit per top-level category (subcategories roll up) | stats |
| `products()` | Every product: units, sales, profit, stock, sold per day, days left, turnover | stats + `stock_levels` |

**The definitions, in one place:**

- **Sales:** item revenue of orders placed in the period, without shipping, leaving out cancelled and refunded orders.
  `orders()` applies the same rule, so order counts and channel totals agree with the stats (the browser check
  showed ₱289,904.50 both ways).
- **Gross profit / margin:** sales − cost of those goods; margin = profit ÷ sales.
- **Average order:** sales ÷ orders, rounded down to the cent.
- **Turnover:** cost of goods sold ÷ average stock value, scaled to a year. "9×" means the shelves empty and
  refill about nine times a year. Average stock value = the sum of daily `closing_value` ÷ days.
- **Days left:** stock now ÷ average sold per day over the **last 30 days**, whatever range is on screen (it's a
  forecast about now, not about the period).
- **Needs reordering:** rows at or below their reorder point, counting only rows someone manages: active product,
  active warehouse and a reorder point above 0. A row with reorder point 0 means "we don't stock this here", not
  "out of stock".

Money is summed in SQL as `DECIMAL` and finished in whole cents with `App\Support\Money` (M3), never as floats.

---

## 6. The API

| Route | Returns | Who |
|---|---|---|
| `GET /api/dashboard?days=30&warehouse_id=` | `period`, `kpis`, `trend`, `top_products`, `stock_by_warehouse`, `running_out` | everyone |
| `GET /api/analytics?days=30&warehouse_id=` | `period`, `kpis`, `channels`, `categories`, `products` | everyone |
| `GET /api/reports/sales.csv` | One line per day, product and warehouse with sales | admin, manager |
| `GET /api/reports/products.csv` | The product table | admin, manager |

All four share [`ReportRequest`](../backend/app/Http/Requests/ReportRequest.php): `days` must be 7, 30 or 90 and
`warehouse_id` must exist, so the page and the CSV always mean the same thing by "last 30 days in CEB-01".

**CSV details** ([`ReportController`](../backend/app/Http/Controllers/ReportController.php)):
- `response()->streamDownload()` writes rows to the browser as they're read, and `lazy(1000)` reads 1,000 rows at
  a time, so a big export never has to fit in memory.
- A **byte-order mark** first (`EF BB BF`) so Excel reads the file as UTF-8.
- **Formula injection:** a product named `=HYPERLINK(...)` would run as a formula in Excel. Text cells starting
  with `= + - @` get a leading `'`; numbers like `-3.00` are left alone.
- The page downloads with a plain `<a href="/api/reports/sales.csv?days=30">`, not axios: the browser sends the
  session cookie itself and saves the file.

Exporting is a **gate**, `export-reports` (admin and manager), like `control-simulator` in M4. `GET /api/user`
gains `can.export_reports`.

---

## 7. Frontend: filters and data

[`api/analytics.ts`](../frontend/src/api/analytics.ts) has the types, `useDashboard(filters)` and
`useAnalytics(filters)`. Two details:

- **`placeholderData: keepPreviousData`:** switching 30 → 7 days keeps the old numbers on screen (dimmed to 70%)
  until the new ones arrive. No spinner, no layout jump.
- **Live updates:** `invalidateStock()` now also invalidates `'dashboard'` and `'analytics'`, so the M4 WebSocket
  events refresh these pages too. Combined with `refreshToday()`, today's numbers on screen are at most about 7
  seconds behind a sale (1.5 s batching plus the 5 s refresh window).

[`ReportFiltersBar`](../frontend/src/pages/analytics/ReportFiltersBar.tsx) is the one row of filters above
everything (date range first, then warehouse). The values live in the URL through `useUrlFilters` (M2), so
`/?days=7&warehouse_id=2` can be refreshed or shared.

---

## 8. Frontend: the charts

No chart library: the three chart pieces are small React components in
[`components/charts`](../frontend/src/components/charts). They follow a few fixed data-visualisation rules:

**Colours were checked, not picked by eye.** Sales are amber `#d28e05`, profit is blue `#338ced`, stock is aqua
`#00a888` (tokens in [`index.css`](../frontend/src/index.css)). A palette validator checked them on the dark card
colour for lightness, colour-blind separation and contrast. The brand yellow `#facc15` failed as a chart colour
(too light next to another series), so charts use a deeper amber from the same family and the brand yellow stays
for buttons and highlights.

**[`TrendChart`](../frontend/src/components/charts/TrendChart.tsx)**, sales (area) and profit (line):
- **One y-axis.** Both are pesos, so they share a scale. Two different units would get two charts, never two axes.
- **Drawn at real pixel size.** A `ResizeObserver` gives the width; every x and y is computed from it, so text never
  stretches. `niceScale()` picks round ticks (0 / 10K / 20K / 30K).
- **Marks:** 2px lines, the sales area at 10% opacity, 1px gridlines in a colour one step off the card.
- **Hover:** the whole plot is the hit target, and the crosshair snaps to the nearest day. Nobody has to aim at a
  2px line. One tooltip lists both series, value first.
- **Keyboard and screen readers:** the chart can be focused, ← → move day by day, it has a summary `aria-label`,
  and **Show as a table** lists every number.

**[`BarList`](../frontend/src/components/charts/BarList.tsx)**, ranked horizontal bars (best sellers, warehouses,
channels, categories): one colour, largest first, every value printed at the end. Bars on one baseline compare
lengths exactly, which a pie or donut can't do.

**[`KpiTile`](../frontend/src/components/charts/KpiTile.tsx):** one number, with its change since the previous
period. The direction is shown by an arrow and a sign as well as colour (green up, orange down), so it never
relies on colour alone. Sales is the one **hero** figure on the page.

---

## 9. The pages

**[`DashboardPage`](../frontend/src/pages/DashboardPage.tsx)** (`/`): filters, KPI row, the trend, best sellers next
to stock by warehouse, then **Running out next** (stock still on the shelf, closest to empty) next to the last six
live events (`ActivityFeed` from M4).

**[`AnalyticsPage`](../frontend/src/pages/analytics/AnalyticsPage.tsx)** (`/analytics`): filters and export
buttons, the KPI row, channels next to categories, then the **product table**. All ~150 products arrive in one
response, so search and sort run in the browser with `useMemo`: no request per click. Empty values (no sales, so no
"days left") always sort last, and the headers set `aria-sort` for screen readers.

---

## 10. Who can do what (additions)

| Action | Staff | Manager | Admin |
|---|---|---|---|
| See the Dashboard and Analytics | ✓ | ✓ | ✓ |
| Download CSV reports | | ✓ | ✓ |

---

## 11. Tests

14 new tests (130 in total).

| File | Proves |
|---|---|
| [`AnalyticsTest`](../backend/tests/Feature/AnalyticsTest.php) (13) | Built on one hand-made week. Sales count on the shop's own day (00:30 Manila = previous UTC date); cancelled and refunded orders are left out; closing stock per day, and today's matches the shelf; re-running replaces instead of adding; a later refund is picked up by the nightly command; every dashboard number (sales, profit, margin, orders, average order, stock value, reordering counts, trend with empty days, best seller, days left); channels, categories and the product table; the warehouse filter; today's refresh throttle; only 7/30/90 days; managers export CSV (UTF-8 mark, header, rows) and staff can't; a signed-out download gets 401 JSON instead of a 500; a formula in a product name is neutralised; the nightly schedule exists |
| [`DatabaseSeederTest`](../backend/tests/Feature/DatabaseSeederTest.php) (+1) | The seeded stats add up to every seeded sale, and the last day's closing stock equals the stock now |

Two tests were checked by breaking the code on purpose: cutting days in UTC fails six tests, and counting refunds
as sales fails five.

---

## 12. Deliberately left for later

| What | Why not now |
|---|---|
| Custom date ranges (a calendar) | 7 / 30 / 90 cover the dashboard's questions; a picker adds UI and validation |
| Shipping and refunds as their own figures | "Sales" is item revenue; a finance view would add shipping, refunds and net revenue |
| An order-level rollup (orders per day per channel) | Counting orders straight from `orders` (indexed on `placed_at`) is fast at this size |
| Charts in the CSV, PDF reports | A spreadsheet is the format people re-use |
| A timezone per warehouse | All three warehouses are in the Philippines (one timezone, UTC+8), so one shop timezone in `config/stockpulse.php` is enough. See below |

**If warehouses ever span timezones.** `daily_product_stats.date` is a day in the *shop's* timezone, the same for
every viewer, so a manager abroad still sees Manila days. That only works while the business has one timezone.
With warehouses in, say, Manila and Los Angeles:

- **Store it per warehouse, by name:** a `timezone` column on `warehouses` (`Asia/Manila`, `America/Los_Angeles`),
  validated with Laravel's `timezone:all` rule and picked from a dropdown. A name, not an offset like `+08:00`:
  the name knows about daylight saving, and a city name can't tell you (San Jose is in the Philippines and California).
- **The rollup would cut each warehouse at its own midnight**, using `$warehouse->timezone` instead of the config.
  The catch: "all warehouses, Dec 4" would then add up different 24-hour windows (Manila's Dec 4 starts 16 hours
  before Los Angeles's).
- **The alternative:** store *hourly* totals in UTC and group them into days at query time, in whatever timezone
  the report asks for. Works for anyone, at 24× the rows.

Either way the table is derived data, so after changing how days are cut, rebuild it with
`php artisan stats:rollup --days=90`. The same applies if `REPORT_TIMEZONE` ever changes.

---

## 13. Try it yourself

```bash
# Watch the rollup work, day by day
docker compose exec php php artisan stats:rollup --days=7

# Compare the stats with the raw orders for one day
docker compose exec php php artisan tinker
>>> DB::table('daily_product_stats')->where('date', today('Asia/Manila')->toDateString())->sum('revenue');
>>> (new App\Queries\SalesAnalytics(App\Support\ReportPeriod::lastDays(1)))->kpis()['sales'];
```

Exercises:
1. Add a **units sold** line to the trend chart's tooltip as a third series. Then think about why it shouldn't share
   the peso axis (hint: one axis per unit, so it belongs in its own small chart).
2. Add **Last 365 days** to the range filter. What has to change in `ReportRequest`, and what does the rollup need
   first? (`stats:rollup --days=365`.)
3. Show **lost sales** (from the M4 simulator counter) next to "Needs reordering" on the dashboard.
