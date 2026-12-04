# StockPulse — Project Plan

> A full-stack enterprise e-commerce dashboard and inventory manager built with React, TypeScript, Tailwind CSS, and Laravel. Features real-time stock analytics, relational database architecture, and containerized deployment with Docker.

## Decisions

| Topic | Decision |
|---|---|
| Order source | Built-in **order simulator** (no real storefront) |
| Locations | **Multi-warehouse** |
| Product variants | **No** (one product = one SKU) |
| Purpose | **Portfolio** project — public demo mode required |
| Deployment | Single **VPS** running Docker Compose |

## Visual design

**Theme: Black & Yellow.** Dark is the default; a light theme (black sidebar, light content) is optional.
Design canvas: https://claude.ai/artifact/Q8J3ELtgWdTVGMcmKhjFCv

| Token | Dark | Light |
|---|---|---|
| Base | `#0A0A0B` | `#F5F5F4` |
| Surface (cards) | `#141416` | `#FFFFFF` |
| Border | `#26262A` | `#E4E4E7` |
| Text | `#F4F4F5` | `#0A0A0B` |
| Muted text | `#A1A1AA` | `#52525B` |
| Accent | `#FACC15` (text on it: `#0A0A0B`) | same |
| Success | `#4ADE80` | `#15803D` |
| Warning (low stock) | `#FB923C` | `#C2410C` |
| Danger (critical) | `#F87171` | `#B91C1C` |

Rules:
- Yellow is used sparingly: the primary button, active nav item, live indicators and highlighted data points.
- Never yellow text on a light background; in light mode yellow is only a fill with black text on it.
- Warnings are **orange**, not yellow, so they don't blend with the brand color.
- Fonts: **Space Grotesk** for headings and big numbers, **Inter** for everything else (tabular numbers on).

## Schema

### Core reference tables

| Table | Key columns |
|---|---|
| `users` | name, email, password, `role` (admin / manager / staff), `is_demo` |
| `categories` | name, slug, `parent_id` (nullable, allows nested categories) |
| `suppliers` | name, contact_name, email, phone, `lead_time_days` |
| `warehouses` | `code` (unique, e.g. `MNL-01`), name, city, address, is_active |
| `products` | `sku` (unique), name, description, `category_id`, `default_supplier_id`, `cost_price`, `sell_price`, image_path, is_active, soft deletes |

### Inventory core

| Table | Key columns |
|---|---|
| `stock_levels` | `product_id`, `warehouse_id`, `quantity`, `reorder_point`, `reorder_qty`. Each product+warehouse pair is unique; quantity can't go below 0. |
| `stock_movements` | `product_id`, `warehouse_id`, `quantity_change` (+ or −), `quantity_after`, `type` (receipt / sale / adjustment / transfer_in / transfer_out / return), `reference_type` + `reference_id` (polymorphic link to the PO, order or transfer that caused it), `unit_cost`, `user_id`, note, created_at. **Append-only.** |
| `stock_transfers` + `stock_transfer_items` | `transfer_number`, from_warehouse, to_warehouse, status, user; per item: product and quantity |

### Purchasing and sales

| Table | Key columns |
|---|---|
| `purchase_orders` | `po_number`, supplier, destination warehouse, `status` (draft → ordered → partially_received → received / cancelled), expected_at, received_at |
| `purchase_order_items` | product, `quantity_ordered`, `quantity_received`, unit_cost |
| `customers` | name, email, city, country (simulated) |
| `orders` | `order_number`, customer, fulfilling warehouse, `channel` (web / marketplace / pos), `status` (pending → paid → fulfilled / cancelled / refunded), totals, placed_at |
| `order_items` | product, quantity, `unit_price`, `unit_cost` (copied at sale time so profit stays accurate if prices change later) |

### Analytics and ops

| Table | Purpose |
|---|---|
| `daily_product_stats` | Rollup per date, product and warehouse: units_sold, revenue, cogs, closing_qty, closing_value. Filled by a nightly job so dashboard charts don't scan raw orders. Days are cut in the shop's timezone (`Asia/Manila`); timestamps stay UTC. |
| `notifications` | Laravel's built-in table, used for low-stock alerts |
| `activity_log` | Audit trail (e.g. spatie/laravel-activitylog) |

## Architecture rules

1. **All stock changes go through one `InventoryService`.** Nothing else writes to `stock_levels` directly. Each change writes the ledger row and updates the level in a single DB transaction.
2. **Prevent overselling with row locks.** Stock is deducted when an order is **placed** (not when it ships): placing an order locks the stock row (`SELECT … FOR UPDATE`), checks quantity and deducts in one transaction. Cancelling or refunding writes a `return` movement that puts the stock back. The simulator places orders concurrently, so this is exercised for real.
3. **The simulator uses the real code path.** A queued job creates orders through the same `OrderService` a human would use. It picks products weighted by popularity, chooses a warehouse with stock, and records a lost sale when nothing is available. Admins and managers can start, stop and set its speed from the UI (managers too, because the public demo signs in as a manager); it switches itself off after 30 minutes.
4. **Real-time events through Laravel Reverb** (queued, and only sent after the database transaction commits):
   - `StockLevelChanged` and `LowStockDetected` on a `warehouse.{id}` channel
   - `OrderPlaced`, `OrderStatusChanged` and `SimulatorUpdated` on a `dashboard` channel

   The frontend listens with Laravel Echo and updates KPIs, tables and alert toasts live.
5. **Demo mode.** "Log in as Manager / Staff" demo buttons, destructive actions blocked for demo users, and a nightly database reset.
6. **Backend layers: Controller → Service → Eloquent, no repositories.** Eloquent already is the data-access layer, and we deliberately depend on MySQL (row locks), so a repository would only wrap it. Instead:
   - **Form Requests** validate input; **Policies** decide who may do what; **API Resources** shape the JSON.
   - **Services** (`InventoryService`, `PurchaseOrderService`, `OrderService`) hold rules that change data, inside transactions.
   - **Query scopes** on models hold reusable filters (`StockLevel::needsAttention()`).
   - **Query classes** in `app/Queries` hold multi-table reports (`WarehouseStockSummary`).
   - Controllers stay thin: authorize, validate, call one of the above, return a resource.
7. **Permissions come from policies, and the frontend reads them.** `GET /api/user` includes a `can` object computed from the policies. The UI uses it only to hide buttons; the API checks every request itself.

## VPS deployment

- **One VPS with a production Docker Compose file** running:
  - Caddy (automatic HTTPS; serves the built React app and proxies `/api` and the WebSocket)
  - php-fpm
  - queue worker
  - scheduler
  - Reverb
  - MySQL
- **GitHub Actions:** run tests and lint → build images and push to GHCR → SSH to the VPS, pull and restart.
- **Ops basics:**
  - Daily `mysqldump` backup
  - `.env` kept only on the server, never in the repo
  - A domain name

## Milestones

### M1 — Foundation ✅ (walkthrough: [docs/M1-WALKTHROUGH.md](M1-WALKTHROUGH.md))
- [x] Rename the project to StockPulse; write the ER diagram ([docs/DATABASE.md](DATABASE.md))
- [x] Migrations and models with relationships
- [x] Seeders: 3 warehouses, 10 categories, 150 products, 20 suppliers, 90 days of past orders
- [x] Sanctum SPA auth and roles (`role:` middleware). Per-model policies came with the CRUD screens in M2.
- [x] App shell: sidebar layout, routing, auth pages

### M2 — Catalog and inventory ✅ (walkthrough: [docs/M2-WALKTHROUGH.md](M2-WALKTHROUGH.md))
- [x] Product, category, supplier and warehouse CRUD with search, filter and pagination
- [x] `InventoryService` and the stock ledger (row locks, all-or-nothing transfers)
- [x] Stock adjustment and transfer screens
- [x] Product detail page: stock per warehouse and movement history
- [x] Policies per model: admin / manager / staff permissions
- [x] Feature tests for stock correctness (37 new, 74 in total)

### M3 — Purchasing and sales ✅ (walkthrough: [docs/M3-WALKTHROUGH.md](M3-WALKTHROUGH.md))
- [x] Purchase order lifecycle, including partial receiving
- [x] Order list and detail pages, fulfillment and refunds (plus placing orders by hand, through the `OrderService` the simulator will use)
- [x] Low-stock detection → "suggest PO" action (Reorder suggestions → Create draft)
- [x] Feature tests for both lifecycles (23 new, 100 in total)

### M4 — Simulator and real-time ✅ (walkthrough: [docs/M4-WALKTHROUGH.md](M4-WALKTHROUGH.md))
- [x] Simulator job, its controls, and Docker services for the queue worker (two copies) and scheduler
- [x] Reverb container, broadcast events, Echo on the frontend
- [x] Live activity feed and alert toasts
- [x] Feature tests for the simulator and the events (16 new, 116 in total)

### M5 — Analytics ✅ (walkthrough: [docs/M5-WALKTHROUGH.md](M5-WALKTHROUGH.md))
- [x] Nightly `daily_product_stats` rollup job (last 35 days each night, so late refunds are counted; today refreshed on demand)
- [x] Dashboard: KPI cards, revenue trend, top sellers, stock value by warehouse, turnover, days of stock left
- [x] Analytics page: sales by channel and category, a sortable product table
- [x] CSV export (daily sales, products), managers and admins
- [x] Feature tests for the rollup, the numbers and the exports (14 new, 130 in total)

### M6 — Ship it
- [ ] Production Dockerfiles, Caddy config, prod Compose file
- [ ] CI/CD pipeline; deploy to the VPS with a domain and HTTPS
- [ ] Demo mode and nightly reset
- [ ] README with screenshots, GIF, architecture diagram and live demo link
