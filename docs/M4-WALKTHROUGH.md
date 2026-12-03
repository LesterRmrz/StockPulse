# M4 walkthrough: Simulator and real-time

M4 makes the shop **move by itself** and makes every screen **update without reloading**. Pretend customers place
orders through the real `OrderService`; every stock change, order and low-stock alert is pushed to open browsers
over a WebSocket. This document follows an event from the moment it happens to the moment it appears on screen.
Read it next to the code: each section links the files.

**What M4 gives you:**
- An order simulator (Slow 6 / Normal 20 / Fast 60 orders a minute) that managers and admins start from the UI.
  It ships its own paid orders after a minute and settles pending ones, and it switches itself off after 30 minutes.
- Real-time updates through **Laravel Reverb**: lists refresh themselves, a live activity feed, low-stock toasts
  and a *Live* indicator.
- Three new Docker services: `queue` (two workers), `scheduler` and `reverb`.
- 16 new backend tests (116 in total).

---

## 1. Try it

After pulling this branch, once:

```bash
docker compose build                                  # the PHP image gains the pcntl extension (Reverb needs it)
docker compose run --rm php composer install          # new package: laravel/reverb
docker compose exec php php artisan migrate           # one new column: orders.user_id
```

`backend/.env` needs the new Reverb settings. Copy the block that starts with `BROADCAST_CONNECTION=reverb` from
`backend/.env.example` into your `backend/.env` (it replaces the old `BROADCAST_CONNECTION=log` line). Then:

```bash
docker compose up -d                                  # starts the 3 new services too
docker compose ps                                     # php, queue (x2), scheduler, reverb, mysql, frontend
docker compose exec php php artisan test              # 116 backend tests
```

Open http://localhost:5173 and sign in as **Manager**:

1. The sidebar shows a yellow **● Live** pill: the browser is connected to Reverb.
2. Open **Simulator**, pick **Fast** and click **Start**. Within a second, orders appear in *Live activity*. A
   minute later they turn *Fulfilled*.
3. Keep it running and open **Inventory** in a second tab: quantities change on their own every couple of seconds.
4. Wait for an orange or red **toast** in the bottom-right corner: a product just went low, critical or out of stock.
5. Open one of the simulator's orders: the timeline says *Placed by: Order simulator*.
6. Place an order or adjust stock by hand in the other tab: it shows up in the first tab's feed too.
7. Click **Stop**. Sign in as **Staff** in another browser: staff see the status but get no buttons.

---

## 2. The big picture

```
 Browser A (clicks)          Laravel (php)                     MySQL
 ───────────────             ─────────────                     ─────
 POST /api/orders ──▶ OrderService::place ──▶ InventoryService ──▶ stock row locked, ledger row written
                                  │                                 COMMIT
                                  │  events dispatched AFTER the commit
                                  ▼
                           jobs table  ◀── one job per event ("send this to Reverb")
                                  │
 queue container (2 workers) ─────┘ runs the job: builds the payload, HTTP POST to Reverb
                                  │
 reverb container ◀───────────────┘ pushes it down every WebSocket subscribed to that channel
                                  │
 Browser A, B, C… ◀───────────────┘ Echo receives ".stock.changed" ──▶ refetch lists, add a feed line, toast
```

The simulator is just another caller of `OrderService`, started by a clock instead of a click:

```
scheduler container: every second ──▶ queue a SimulatorTick job ──▶ worker: OrderSimulator::tick()
                                                                         └──▶ OrderService::place (same path as above)
```

Why three new containers? Each one is a **long-running process**, and Docker runs one process per container:

| Service | Command | Job |
|---|---|---|
| `queue` (×2) | `php artisan queue:work` | Runs queued jobs: simulator ticks and broadcasts |
| `scheduler` | `php artisan schedule:work` | A clock: checks `routes/console.php` every second |
| `reverb` | `php artisan reverb:start` | The WebSocket server browsers stay connected to |

All four Laravel containers use the **same image and code** (`x-laravel` in [`docker-compose.yml`](../docker-compose.yml)
is a YAML anchor that each copies), only the command differs.

---

## 3. Broadcast events

An event is a small class that says "this happened". Implementing `ShouldBroadcast` tells Laravel to also send it
to Reverb. They live in [`backend/app/Events`](../backend/app/Events):

| Event | Sent when | Channel | Name in the browser |
|---|---|---|---|
| `StockLevelChanged` | Any ledger row is written | `private-warehouse.{id}` | `.stock.changed` |
| `LowStockDetected` | A level gets **worse**: ok → low → critical → out | `private-warehouse.{id}` | `.stock.low` |
| `OrderPlaced` | An order is placed | `private-dashboard` | `.order.placed` |
| `OrderStatusChanged` | Paid, fulfilled, cancelled or refunded | `private-dashboard` | `.order.updated` |
| `SimulatorUpdated` | Started, stopped, speed changed | `private-dashboard` | `.simulator.updated` |

Every event has the same four parts. [`StockLevelChanged`](../backend/app/Events/StockLevelChanged.php):

```php
class StockLevelChanged implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    public function __construct(public StockMovement $movement) {}

    public function broadcastOn(): array        // WHO hears it
    {
        return [new PrivateChannel('warehouse.'.$this->movement->warehouse_id)];
    }

    public function broadcastAs(): string       // its NAME
    {
        return 'stock.changed';
    }

    public function broadcastWith(): array      // WHAT it carries (the JSON the browser gets)
    {
        return ['product' => [...], 'quantity_after' => ..., 'status' => 'low', 'reference' => ['label' => 'SP-24039'], ...];
    }
}
```

**Two interfaces, two important choices:**

1. **`ShouldBroadcast`** (not `ShouldBroadcastNow`): the event is put on the **queue**, and a worker sends it. The
   request that sold the item doesn't wait for Reverb, and if Reverb is down, the sale still succeeds. The cost is a
   small delay (the worker picks it up within a second).
2. **`ShouldDispatchAfterCommit`**: Laravel holds the event until the database transaction **commits**. Without it,
   this could happen:

   ```
   order line 1 (lamp): stock 12 → 11, StockLevelChanged sent  ← browser shows 11
   order line 2 (cable): not enough stock → whole order ROLLED BACK, lamp is 12 again
   ```

   With it, the event is dropped on rollback. `ShouldDispatchAfterCommit` is an empty **marker interface**: Laravel's
   event dispatcher checks `instanceof ShouldDispatchAfterCommit` and, inside a transaction, hands the event to the
   transaction manager, which sends it on COMMIT and discards it on rollback.

   In today's setup there's a second, accidental safety net: the database queue writes the job row with the same
   MySQL connection, so it's *inside* the transaction and a rollback deletes it too. (Removing the interface and
   placing a failing order changes nothing visible; that was tested.) The interface is what still protects you when
   the queue moves out of MySQL (Redis) or an event isn't queued: then the job would leave at once and a worker
   would announce a sale that never happened. `BroadcastTest::test_an_order_that_rolls_back_announces_nothing`
   checks the interface on its own (`Event::fake()` records dispatches whatever the queue is): removing it makes
   the test fail.

**Where they are dispatched:**

- [`InventoryService::apply()`](../backend/app/Services/InventoryService.php): every ledger row (sale, receipt,
  adjustment, transfer, return) goes through it, so one line covers them all:

  ```php
  StockLevelChanged::dispatch($movement);

  $before = StockStatus::for($oldQuantity, $level->reorder_point);
  $after = StockStatus::for($newQuantity, $level->reorder_point);
  if ($after->isWorseThan($before)) {
      LowStockDetected::dispatch($level, $after, $newQuantity);
  }
  ```

  `isWorseThan` (new, on [`StockStatus`](../backend/app/Enums/StockStatus.php)) compares severity: ok 0, low 1,
  critical 2, out 3. A product that stays low while it keeps selling doesn't alert again; it alerts once per step
  down.
- [`OrderService`](../backend/app/Services/OrderService.php): `OrderPlaced` at the end of `place()`,
  `OrderStatusChanged` after each step.

---

## 4. Private channels: who may listen

A **channel** is a named stream. `private-` channels need permission: before joining, the browser asks Laravel.

[`routes/channels.php`](../backend/routes/channels.php):

```php
Broadcast::channel('dashboard', fn (User $user) => true);
Broadcast::channel('warehouse.{warehouse}', fn (User $user, Warehouse $warehouse) => true);
```

`true` = any signed-in user. `{warehouse}` is route-model binding, like in a URL: a warehouse id that doesn't exist
is refused with 403. This is where "staff only hear their own warehouses" would go (M2 exercise 3).

The permission check is a normal API route, registered in [`bootstrap/app.php`](../backend/bootstrap/app.php):

```php
->withBroadcasting(
    __DIR__.'/../routes/channels.php',
    ['prefix' => 'api', 'middleware' => ['api', 'auth:sanctum']],
)
```

That creates `POST /api/broadcasting/auth`, under `/api` and behind Sanctum, so it uses the **same session cookie**
as every other API call. The full handshake:

```
1. browser ── WebSocket ──▶ reverb          "hello, app key stockpulse-dev-key"   ◀── socket_id 1234.5678
2. browser ── POST /api/broadcasting/auth ──▶ Laravel   {socket_id, channel_name: "private-dashboard"}
             Laravel runs the channels.php rule for this user ─▶ true ─▶ signs "1234.5678:private-dashboard"
             with REVERB_APP_SECRET                                  ◀── {auth: "stockpulse-dev-key:9f3a…"}
3. browser ── WebSocket ──▶ reverb          "subscribe private-dashboard, here's the signature"
             Reverb checks the signature with the same secret ─▶ subscribed
```

The browser never sees the secret, so it can't forge a signature. That's why the **key** can be public
(`frontend/.env.development`) but the **secret** stays in `backend/.env`.

---

## 5. Reverb and the connection settings

[`backend/.env`](../backend/.env.example):

```ini
BROADCAST_CONNECTION=reverb          # was "log": events were only written to the log file
REVERB_APP_ID=stockpulse
REVERB_APP_KEY=stockpulse-dev-key    # public: the browser sends it
REVERB_APP_SECRET=stockpulse-dev-secret
REVERB_HOST=reverb                   # how Laravel reaches Reverb INSIDE Docker (the service name)
REVERB_PORT=8080
REVERB_SCHEME=http
```

Laravel and the browser reach Reverb by **different addresses**:

| Who | Address | Why |
|---|---|---|
| Laravel (php, queue) | `http://reverb:8080` | Inside Docker's network, a service name is a hostname |
| Browser | `ws://localhost:5173/app/...` | Vite's proxy forwards `/app` to `ws://reverb:8080` |

[`frontend/vite.config.ts`](../frontend/vite.config.ts):

```ts
'/app': { target: 'ws://reverb:8080', ws: true },
```

`ws: true` lets the proxy upgrade the connection to a WebSocket. Going through Vite keeps the app on **one
address**, the same trick as `/api`, and the same layout production will use (Caddy in M6).

The PHP image gained the **`pcntl`** extension ([`docker/php/Dockerfile`](../docker/php/Dockerfile)): Reverb
refuses to start without it, and the queue worker uses it to stop a stuck job and to finish the current job before
shutting down.

---

## 6. The queue and the scheduler

Both were already configured (`QUEUE_CONNECTION=database`: jobs are rows in the `jobs` table); M4 starts the
processes that use them.

**`queue`** runs `php artisan queue:work`: a loop that takes the oldest job from `jobs`, runs it, deletes it,
repeat. Two copies (`deploy: replicas: 2`), so two jobs run **at the same time**. That's on purpose: two simulator
ticks can try to sell the same last unit, which is exactly what the row locks from M2 are for (see §8).

> **`queue:work` loads your code once.** After you change a job, an event or a service it uses, run
> `docker compose restart queue`, or the workers keep running the old code.

**`scheduler`** runs `php artisan schedule:work`, which checks [`routes/console.php`](../backend/routes/console.php)
every second:

```php
Schedule::job(new SimulatorTick)
    ->everySecond()
    ->when(fn () => app(OrderSimulator::class)->isSwitchedOn());
```

- `everySecond()`: Laravel's sub-minute scheduling.
- `when(...)`: checked before **each** run. While the simulator is off, nothing is queued; turning it on takes
  effect within a second.
- It only **queues** the job (`Schedule::job`). The scheduler stays a light clock; the workers do the work.
- Right after the `scheduler` container (re)starts, it waits for the next full minute before its first run. If you
  restart it with the simulator on, ticks begin up to 60 seconds later; after that, every second.

See it: `docker compose exec php php artisan schedule:list`.

---

## 7. The simulator: `OrderSimulator`

[`app/Services/OrderSimulator.php`](../backend/app/Services/OrderSimulator.php), called once a second by
[`SimulatorTick`](../backend/app/Jobs/SimulatorTick.php):

```
tick()
 ├── off?            return
 ├── past stops_at?  stop() and tell everyone            (it never runs all night by accident)
 ├── place orders:   Normal = 20/min = 0.33/s → one order a third of the time
 └── moveOrdersAlong()
```

**Placing one order** (`placeOne()`), step by step:

1. **Basket** (`pickBasket`): how many lines (`Demand::LINES_PER_ORDER`: mostly 1, sometimes 4), and for each line
   a product weighted by **popularity**: units sold in the last 30 days + 1. Best sellers sell more often; the +1
   lets a new product sell sometimes. Popularity is cached for 10 minutes (one query instead of one per order).
2. **Warehouse** (`pickWarehouse`): among **active** warehouses, the one that can fill the most lines. Lines it
   can't fill are dropped (the customer buys what's there). Inactive products are never picked.
3. **Nothing anywhere?** That's a **lost sale**: counted, no order. The Simulator page shows the number; it's the
   signal to restock with a purchase order.
4. **Place it** through `OrderService::place()`: the same validation of stock, prices copied, ledger rows, events.
   8% are placed *pending* (paying by bank transfer later). In-store (`pos`) sales are fulfilled straight away.
5. If `InsufficientStockException` is thrown, another order took the stock between step 2 and the row lock.
   It's counted as a lost sale, exactly what a real shop would see.

**Moving older orders along** (`moveOrdersAlong()`), the warehouse team's side:

| Its orders that are… | After | Become |
|---|---|---|
| paid | 1 minute | fulfilled (shipped) |
| pending | 2 minutes | 75% paid, 25% cancelled (stock comes back) |

Only the simulator's **own** orders, found by the new `orders.user_id` column: a person's order is never touched.
The timings are in [`config/stockpulse.php`](../backend/config/stockpulse.php) under `simulator`.

**Who is the simulator?** A real `users` row, `simulator@stockpulse.test`, named *Order simulator*, created the
first time it's needed (`user()`, with `firstOrCreate`). Its password is 40 random characters nobody knows, so
nobody can sign in as it. Its name appears in the ledger's *By* column and on orders as *Placed by*.

**Shared with the seeder:** the order shape (lines per order, units per line, channel mix) moved to
[`App\Support\Demand`](../backend/app/Support/Demand.php), and the 90-day history seeder uses the same constants. New orders
look like old ones.

**Where is "on/off" stored?** In the **cache** (`simulator.state`: on, speed, started_at, stops_at), not a table.
It's a setting, not business data; if the cache is cleared, the simulator is simply off.

---

## 8. Concurrency, for real

With two workers, two ticks run at the same time. Say both want the last USB-C Hub at MNL-01:

```
worker 1: pickWarehouse sees 1 left ─▶ place ─▶ LOCK row ─▶ 1 - 1 = 0 ─▶ COMMIT
worker 2: pickWarehouse sees 1 left ─▶ place ─▶ LOCK row (waits for worker 1…) ─▶ sees 0 ─▶ InsufficientStockException
                                                                                            ─▶ rolled back, lost sale
```

`pickWarehouse` reads without a lock (fast, may be out of date); `InventoryService` re-checks **under** the lock
(always right). The cheap check picks a good warehouse; the locked check guarantees correctness. After two runs of
about 90 simulated orders each, the ledger check from DATABASE.md still finds 0 mismatches.

---

## 9. The API

| Route | Does | Who |
|---|---|---|
| `GET /api/simulator` | Status: running, speed, stops_at, orders placed and lost sales since the last start | everyone |
| `PUT /api/simulator` `{running, speed}` | Start, change speed (restarts the 30-minute timer), or stop | admin, manager |
| `POST /api/broadcasting/auth` | Channel permission (§4), called by Echo | signed in |

The simulator isn't a model, so instead of a policy class it uses a **gate**, defined in
[`AppServiceProvider`](../backend/app/Providers/AppServiceProvider.php):

```php
Gate::define('control-simulator', fn (User $user) => $user->hasRole(Role::Admin, Role::Manager));
```

and checked the same way: `Gate::authorize('control-simulator')`. `GET /api/user` gains `can.control_simulator`.

> The plan said admins only. Managers were added because the public demo signs in as a manager, and the simulator is
> what makes the demo come alive. It isn't destructive: it only places orders the normal way.

Orders now say who placed them: `orders.user_id` (nullable, *set null* if the user is deleted), filled by
`OrderService::place($data, $user)`, shown as `placed_by` in `OrderResource`.

---

## 10. Frontend: the connection

**[`lib/echo.ts`](../frontend/src/lib/echo.ts)** creates the connection. Reverb speaks the Pusher protocol, so Echo
uses the `pusher-js` client:

```ts
new Echo({
  broadcaster: 'reverb',
  key: import.meta.env.VITE_REVERB_APP_KEY,   // from frontend/.env.development
  Pusher,
  wsHost: window.location.hostname,           // this page's address: Vite proxies /app to Reverb
  wsPort: port ?? 80,
  enabledTransports: ['ws', 'wss'],           // WebSocket only, no slow HTTP fallback
  authorizer: (channel) => ({ authorize: (socketId, callback) => { api.post('/broadcasting/auth', …) } }),
})
```

The custom `authorizer` sends step 2 of the handshake (§4) with our own `api` client, so the cookie and CSRF header
go along like any other request.

**[`realtime/RealtimeProvider.tsx`](../frontend/src/realtime/RealtimeProvider.tsx)** opens it and listens. It sits
in `AppShell` (in [`layouts/AppLayout.tsx`](../frontend/src/layouts/AppLayout.tsx)), which exists only while
someone is signed in, so signing out closes the socket. In one `useEffect`:

```ts
if (warehouseIds === undefined) return            // wait for the warehouse list: we need it to pick channels
const echo = createEcho()

echo.private('dashboard')
  .listen('.order.placed', (order) => { add({ kind: 'order.placed', order }); refreshSoon() })
  .listen('.simulator.updated', (status) => queryClient.setQueryData(['simulator'], status))

for (const name of channels)                      // warehouse.1, warehouse.2, warehouse.3
  echo.private(name)
    .listen('.stock.changed', …)
    .listen('.stock.low', (alert) => { add(…); toast.show(…) })

return () => echo.disconnect()                    // cleanup: sign-out, or the warehouse list changed
```

- The **leading dot** in `.order.placed` means "exactly this name". Without it, Echo would prefix the
  `App.Events` namespace and look for `App.Events.order.placed`.
- **`refreshSoon()`** reuses `invalidateStock()` from M2/M3: TanStack Query refetches the lists that are on screen.
  At Fast speed events come several times a second, so it waits 1.5 s and refetches **once** for everything that
  arrived in that time.
- **`setQueryData`** for the simulator: the event already contains the new status, so it goes straight into the
  cache, with no request.

**Connection state** comes from pusher-js (`connecting` → `connected`, `unavailable` when Reverb can't be reached).
[`LiveIndicator`](../frontend/src/realtime/LiveIndicator.tsx) shows it in the sidebar and on the Simulator page:
yellow pulsing = live (the design rule's "live indicator" use of yellow), red = offline.

---

## 11. Frontend: feed, toasts, Simulator page

**The activity feed** is state in `RealtimeProvider` (newest first, at most 50), exposed with
`useRealtime()` from [`realtime-context.ts`](../frontend/src/realtime/realtime-context.ts). Because the provider
wraps every page, the feed keeps its lines when you visit another page and come back. Each line is a
**discriminated union**:

```ts
type ActivityEvent =
  | { kind: 'order.placed' | 'order.updated'; order: OrderEvent }
  | { kind: 'stock.changed'; movement: StockEvent }
  | { kind: 'stock.low'; alert: LowStockEvent }
```

`kind` tells TypeScript which other field exists: inside `case 'stock.low':`, `item.alert` is known to be there.
[`ActivityFeed`](../frontend/src/pages/simulator/ActivityFeed.tsx) uses one `switch` for the icon and one for the
text. Sales are skipped in the feed (the order line already says it), every other ledger row is shown.

**Toasts** ([`toast/ToastProvider.tsx`](../frontend/src/toast/ToastProvider.tsx)): `useToast().show({ title,
body, tone })` from anywhere. At most 4 at once, each disappears after 7 seconds, and `aria-live="polite"` lets
screen readers announce them. Same file split as auth: the context and hook in `toast-context.ts`, the component in
`ToastProvider.tsx` (Vite's hot reload wants component files to export only components).

**[`SimulatorPage`](../frontend/src/pages/simulator/SimulatorPage.tsx)** (`/simulator`): status, speed buttons
(a `radiogroup`), Start/Stop, four stats, and the feed. Picking a speed while running restarts it at that speed.
`useSimulator()` refetches every 5 s **only while running** (`refetchInterval` as a function), to keep the counters
fresh; start/stop arrive instantly over the socket.

**Bundle split** ([`vite.config.ts`](../frontend/vite.config.ts)): Echo and pusher-js pushed the single JS file over
Vite's 500 kB warning. `advancedChunks` now puts React, the realtime libraries and other libraries in their own
files. They change rarely, so after a deploy browsers keep them cached and only re-download the app's own code.

---

## 12. Who can do what (additions)

| Action | Staff | Manager | Admin |
|---|---|---|---|
| See the simulator status and the live feed | ✓ | ✓ | ✓ |
| Start, stop, change speed | | ✓ | ✓ |
| Receive real-time updates (all channels) | ✓ | ✓ | ✓ |

---

## 13. Tests

16 new tests (116 in total).

| File | Proves |
|---|---|
| [`SimulatorTest`](../backend/tests/Feature/SimulatorTest.php) (11) | Everyone sees the status, only managers and admins control it (and the `can` flag says so); a speed is required; start/stop is broadcast; a tick places an order through `OrderService` as the simulator's user and the ledger matches; it buys from a warehouse that has the stock; never from inactive products or warehouses; nothing in stock = a lost sale; it switches itself off after its time; nothing happens while off; it ships and settles its own orders but never a person's; the order shows *Placed by* |
| [`BroadcastTest`](../backend/tests/Feature/BroadcastTest.php) (5) | Placing and fulfilling an order dispatches `OrderPlaced`, `StockLevelChanged` and `OrderStatusChanged`; a rolled-back order dispatches nothing (after-commit); low stock alerts once per step down (low, critical, out); the stock payload has what the screen needs (status, reference label, channel name); only signed-in users can join private channels, and a missing warehouse is refused |

How events are tested without a Reverb server:
- `Event::fake([...])` swaps the dispatcher for a recorder: `assertDispatched`, `assertNotDispatched`.
- In `phpunit.xml`, `BROADCAST_CONNECTION=null`: broadcasts go nowhere. The channel test switches to the `reverb`
  driver for one test, because signing happens inside Laravel (no server needed).
- `$this->travel(31)->minutes()` moves Laravel's clock, to test the auto-stop and "ship after a minute".

---

## 14. Deliberately left for later

| What | Why not now |
|---|---|
| Saved alert history (Laravel `notifications` table, a bell icon) | Toasts cover the demo; storing them needs a read/unread model per user |
| Alerts only for my warehouses | Needs the `user_warehouse` table from M2 exercise 3; channels.php is ready for it |
| Live dashboard KPIs | The dashboard itself is M5; it will listen to the same `dashboard` channel |
| A Redis queue | The database queue keeps up with Fast (about 5 jobs a second); Redis is a later scale step |
| Simulator deliveries (auto-receiving purchase orders) | Restocking is left to people on purpose: lost sales are the cue to act |

---

## 15. Try it yourself

```bash
# Watch the jobs flow while the simulator runs
docker compose logs -f queue

# Broadcast an event by hand and watch it arrive in the browser's feed
docker compose exec php php artisan tinker
>>> $m = App\Models\StockMovement::latest('id')->first();
>>> App\Events\StockLevelChanged::dispatch($m);
// (a sale won't show: the feed skips sales. Try an adjustment's movement instead)

# Stop Reverb and watch the indicator turn red, then start it again
docker compose stop reverb
docker compose start reverb
```

Exercises:
1. Add a **Mute alerts** switch to the Simulator page that stops low-stock toasts (hint: a boolean in
   `RealtimeProvider`, exposed through the context; check it before `toast.show`).
2. Show the **orders per minute actually achieved** next to the target speed (hint: count `order.placed` events whose
   `placed_by` is *Order simulator* in the last 60 seconds).
3. Send a toast to the person who placed an order when it's **fulfilled** by someone else (hint: a private channel
   per user, `App.Models.User.{id}`, which Laravel's default channels.php had and M4 removed).
