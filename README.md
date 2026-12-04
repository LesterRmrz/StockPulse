# StockPulse

> A full-stack enterprise e-commerce dashboard and inventory manager built with React, TypeScript, Tailwind CSS, and Laravel. Features real-time stock analytics, relational database architecture, and containerized deployment with Docker.

![The StockPulse dashboard: sales, gross profit, orders, stock value and a daily sales and profit chart](docs/screenshots/dashboard.png)

**Status:** milestones 1–5 are done. It runs locally with one `docker compose up` (see [Getting started](#getting-started));
a hosted live demo comes with milestone 6.

## Live updates

![The order simulator running: new orders appear in the live feed and the dashboard figures update by themselves](docs/screenshots/live.gif)

A built-in order simulator plays pretend customers who buy through the real order code. Every sale, delivery and
stock change is broadcast over WebSockets (Laravel Reverb), so every open page updates itself without a reload.

## Features

**Inventory**
- Product catalog with categories (one level of subcategories) and suppliers: search, filters, pagination
- Stock per product per warehouse, with low / critical / out-of-stock status
- Stock adjustments and transfers between warehouses, recorded in an append-only ledger
  (row-locked, so two people can never sell or move the same unit twice)
- Full movement history per product: sales, receipts, returns, adjustments, transfers

**Buying and selling**
- Purchase orders with partial deliveries, and reorder suggestions that turn low stock into draft orders
- Sales orders: stock is reserved the moment an order is placed, and returned on cancellation or refund

**Real time**
- An order simulator: pretend customers buying through the real order code, two at a time
- Lists refresh themselves, plus a live activity feed and low-stock alerts

**Analytics**
- Dashboard and analytics page: sales and profit trends, sales by channel and category, best sellers,
  stock value, turnover and days of stock left
- Built from a nightly daily rollup, with today kept current; CSV export

**Access**
- Roles: admin, manager and staff, each with their own permissions, plus one-click demo accounts

## Screenshots

| Analytics | Inventory | Purchase orders |
|---|---|---|
| ![Analytics page: KPIs, sales by channel and by category, CSV export buttons](docs/screenshots/analytics.png) | ![Inventory page: stock per product and warehouse, most urgent first, with out-of-stock and critical badges](docs/screenshots/inventory.png) | ![Purchase orders page: orders to suppliers with status, expected date and quantity received](docs/screenshots/purchase-orders.png) |

## Docs

- [docs/PLAN.md](docs/PLAN.md): the roadmap. [docs/DATABASE.md](docs/DATABASE.md): the schema.
- How each milestone works, explained part by part: [M1: foundation](docs/M1-WALKTHROUGH.md),
  [M2: catalog and inventory](docs/M2-WALKTHROUGH.md), [M3: purchasing and sales](docs/M3-WALKTHROUGH.md),
  [M4: simulator and real-time](docs/M4-WALKTHROUGH.md), [M5: analytics](docs/M5-WALKTHROUGH.md).

## Tech stack

| Layer      | Technology                                   |
|------------|----------------------------------------------|
| Frontend   | React 19, TypeScript, Vite, Tailwind CSS, TanStack Query, Laravel Echo |
| Backend    | Laravel 13 (PHP 8.4), Laravel Sanctum, Laravel Reverb (WebSockets) |
| Database   | MySQL 8.0                                    |
| Dev setup  | Docker Compose (everything runs in containers) |

## Getting started

**Requirements:** [Docker Desktop](https://www.docker.com/products/docker-desktop/) and Git. No local PHP, Composer, Node or MySQL needed.
(Optional: install Node and run `npm ci` in `frontend/` so your editor can find the TypeScript types. The app
itself uses the copy inside the container.)

```bash
# 1. Clone the repository
git clone https://github.com/LesterRmrz/StockPulse.git
cd StockPulse

# 2. Create the backend environment file
cp backend/.env.example backend/.env

# 3. Build the PHP image and install backend dependencies
#    (they go into a Docker volume, not backend/vendor: much faster on Windows and macOS)
docker compose build
docker compose run --rm php composer install
docker compose run --rm php php artisan key:generate

# 4. Start everything
docker compose up -d

# 5. Create the database tables and load the demo data (about a minute)
docker compose exec php php artisan migrate:fresh --seed
```

Then open http://localhost:5173 and sign in with `admin@stockpulse.test` / `password`, or click a demo button.
The seeded accounts are listed in [docs/M1-WALKTHROUGH.md](docs/M1-WALKTHROUGH.md#1-running-it).

| URL                        | What it is                          |
|----------------------------|-------------------------------------|
| http://localhost:5173      | The app (React frontend)            |
| http://localhost:8000      | Laravel backend (API)               |

The frontend forwards every `/api/...` request to Laravel, and the `/app` WebSocket to Reverb, through Vite's proxy, so
the app only ever talks to port 5173.

## Common commands

```bash
docker compose up -d            # start
docker compose stop             # pause (keeps containers)
docker compose down             # stop and remove containers (database is kept)
docker compose logs -f php      # follow backend logs
docker compose logs -f queue    # follow queued jobs (simulator ticks, broadcasts)
docker compose exec php php artisan stats:rollup --days=90  # rebuild the dashboard history (the nightly job does 35 days)
docker compose restart queue    # after changing a job, event or service: the workers load code once

docker compose exec php php artisan <command>      # run Laravel commands
docker compose exec php php artisan migrate:fresh --seed  # rebuild the database with fresh demo data
docker compose exec php php artisan test           # backend tests (uses the stockpulse_testing database)
docker compose exec frontend npm run lint          # frontend lint
docker compose exec frontend npm run build         # frontend type-check + production build
docker compose exec frontend npm install <package> # add a frontend package
docker compose exec php composer require <package> # add a backend package
```

> The test database `stockpulse_testing` is created automatically on a fresh MySQL volume. If your volume
> already existed before M1, create it once:
> `docker compose exec mysql mysql -uroot -proot -e "CREATE DATABASE IF NOT EXISTS stockpulse_testing"`

> `docker compose down -v` also deletes the database and the backend packages volume — use it only for a fresh
> start, then repeat steps 3–5.

> **Why `backend/vendor` may be empty or out of date on your PC:** the PHP packages live in a Docker volume
> (`backend_vendor`) so the API stays fast. The app doesn't need the folder on your PC; your editor uses it for
> PHP autocomplete. If you have PHP and Composer installed, `composer install` in `backend/` fills it.

## Project structure

```
my-project/
├── backend/             # Laravel API
├── frontend/            # React + TypeScript (Vite)
├── docker/php/          # Dockerfile and dev PHP settings for the PHP container
├── docker/mysql/        # Creates the test database on first start
├── docs/                # Plan, database reference, milestone walkthroughs
└── docker-compose.yml   # php (API), queue (x2), scheduler, reverb (WebSockets), mysql, frontend
```
