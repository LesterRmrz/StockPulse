# StockPulse database

MySQL 8. Every table is created by a Laravel migration in
[`backend/database/migrations`](../backend/database/migrations). Rebuild everything with demo data:

```bash
docker compose exec php php artisan migrate:fresh --seed
```

## Entity-relationship diagram

```mermaid
erDiagram
    users ||--o{ stock_movements : "made (optional)"
    users ||--o{ purchase_orders : "created (optional)"
    users ||--o{ stock_transfers : "requested (optional)"
    users ||--o{ orders : "placed (optional)"

    categories ||--o{ categories : "parent of"
    categories ||--o{ products : contains
    suppliers ||--o{ products : "default supplier of"
    suppliers ||--o{ purchase_orders : receives

    products ||--o{ stock_levels : "stocked as"
    warehouses ||--o{ stock_levels : holds
    products ||--o{ stock_movements : ""
    warehouses ||--o{ stock_movements : ""

    warehouses ||--o{ purchase_orders : "delivered to"
    purchase_orders ||--|{ purchase_order_items : has
    products ||--o{ purchase_order_items : ""

    customers ||--o{ orders : places
    warehouses ||--o{ orders : "fulfils"
    orders ||--|{ order_items : has
    products ||--o{ order_items : ""

    warehouses ||--o{ stock_transfers : "from / to"
    stock_transfers ||--|{ stock_transfer_items : has
    products ||--o{ stock_transfer_items : ""

    orders ||--o{ stock_movements : "reference (polymorphic)"
    purchase_orders ||--o{ stock_movements : "reference (polymorphic)"
    stock_transfers ||--o{ stock_movements : "reference (polymorphic)"

    products ||--o{ daily_product_stats : "summarised in"
    warehouses ||--o{ daily_product_stats : ""
```

How to read the crow's-foot notation: `||--o{` means "one to zero-or-many", `||--|{` means "one to one-or-many"
(an order always has at least one line).

## Tables

| Table | One row is… | Notes |
|---|---|---|
| `users` | A person who can sign in | `role` = admin / manager / staff, `is_demo` marks the public demo accounts |
| `categories` | A product category | `parent_id` allows nesting |
| `suppliers` | A company we buy from | `lead_time_days` drives reorder points |
| `warehouses` | A stock location | `code` like `MNL-01` is unique |
| `products` | One SKU | Soft-deleted, so history stays intact. Money is `DECIMAL(10,2)` |
| `stock_levels` | Quantity of one product in one warehouse | Unique per (product, warehouse). `quantity` is `UNSIGNED` |
| `stock_movements` | One change in stock | **Append-only ledger.** Signed `quantity_change`, `quantity_after`, polymorphic `reference` |
| `stock_transfers` / `_items` | Moving stock between warehouses | Writes `transfer_out` + `transfer_in` movements |
| `purchase_orders` / `_items` | Buying stock from a supplier | `quantity_received` allows partial deliveries. Timestamps per step: `ordered_at`, `received_at`, `cancelled_at` (M3) |
| `customers` | A (simulated) buyer | |
| `orders` / `order_items` | A sale | Items copy `unit_price` and `unit_cost` at the time of sale. Timestamps per step: `placed_at`, `fulfilled_at`, `cancelled_at`, `refunded_at` (M3). `user_id` = who placed it: a person, the *Order simulator* user, or null for the seeded history (M4) |
| `daily_product_stats` | One day, one product, one warehouse (M5) | **Derived, rebuildable:** units sold, revenue and cost of orders placed that day (not cancelled or refunded), plus the stock left at the end of the day. `date` is a day in the shop's timezone (`config/stockpulse.php`). Unique per (date, product, warehouse). Rebuild with `php artisan stats:rollup --days=90` |

**Timestamps are UTC; reports use the shop's day.** Every `*_at` column is stored in UTC. Analytics cut days at
midnight in `Asia/Manila` (16:00 UTC), so an order placed at 00:30 Manila time counts toward that Manila day, even
though its UTC date is the day before. `App\Support\ReportPeriod` does the conversion.

## The inventory rule

For every product and warehouse:

```
stock_levels.quantity  ==  SUM(stock_movements.quantity_change)
```

`stock_levels` is a fast cache of the ledger. It's what you query for "how many do we have right now".
The ledger is what you query for "why" and "when". Both are written in the same database transaction,
and `DatabaseSeederTest::test_stock_levels_match_the_ledger` checks the rule holds.

Check it by hand at any time:

```sql
SELECT COUNT(*) AS mismatches
FROM stock_levels sl
LEFT JOIN (SELECT product_id, warehouse_id, SUM(quantity_change) AS total
           FROM stock_movements GROUP BY product_id, warehouse_id) m
  ON m.product_id = sl.product_id AND m.warehouse_id = sl.warehouse_id
WHERE COALESCE(m.total, 0) <> sl.quantity;
```

## Delete behaviour

| Foreign key | On delete | Why |
|---|---|---|
| `products.category_id` | restrict | Can't delete a category that still has products |
| `stock_levels`, `stock_movements`, `*_items` → `products` | restrict | History must never lose its product. Products are soft-deleted instead |
| `*_items` → their header (order, PO, transfer) | cascade | Lines can't exist without their header |
| `*.user_id`, `created_by` | set null | Deleting a user keeps their records, just without a name |
| `categories.parent_id`, `products.default_supplier_id` | set null | Optional links |
| `daily_product_stats` → `products`, `warehouses` | cascade | Derived data: the rollup can rebuild it |

## Indexes (beyond primary and foreign keys)

| Index | Serves |
|---|---|
| `stock_movements (product_id, warehouse_id, created_at)` | Movement history on the product page |
| `stock_movements (type, created_at)` | "Sales in the last 30 days" analytics |
| `orders (placed_at)`, `(status, placed_at)`, `(warehouse_id, placed_at)` | Dashboard and order lists |
| `stock_levels (warehouse_id, quantity)` | Low-stock lists per warehouse |
| `products (name)` | Search by name |
| `daily_product_stats (date, product_id, warehouse_id)` unique | One row per day per stock row; dashboard ranges by date |
| `daily_product_stats (product_id, date)`, `(warehouse_id, date)` | Per-product numbers, and the warehouse filter |

## Stock status

Not stored: computed from `quantity` and `reorder_point` (`App\Enums\StockStatus`):

| Status | Rule |
|---|---|
| Out | quantity = 0 |
| Critical | quantity ≤ reorder_point ÷ 3 |
| Low | quantity ≤ reorder_point |
| OK | otherwise |
