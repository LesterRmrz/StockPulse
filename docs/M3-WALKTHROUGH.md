# M3 walkthrough: Purchasing and sales

M3 adds the two ways stock normally moves: **in** from suppliers (purchase orders) and **out** to customers
(sales orders). This document explains every part in the order a request flows through it. Read it next to the
code: each section links the files.

**What M3 gives you:**
- Purchase orders: draft → sent to the supplier → received (in one or several deliveries), or cancelled.
- Sales orders: placed (stock is taken right away) → paid → fulfilled, or cancelled / refunded (stock comes back).
- "Reorder suggestions": low stock grouped into ready-made draft purchase orders.
- 23 new backend tests (100 in total).

The tables (`purchase_orders`, `orders`, `customers` and their items) already existed since M1, and the seeder
filled them with 90 days of history. M3 adds the **rules** for changing them, and the screens.

---

## 1. Try it

```bash
docker compose up -d
docker compose exec php php artisan migrate     # one new migration (two timestamp columns)
docker compose exec php php artisan test        # 100 backend tests
```

Open http://localhost:5173, sign in as admin (`admin@stockpulse.test` / `password`) or Manager, then:

1. **Purchase orders → Reorder suggestions**. Each card is one supplier + one warehouse. Click **Create draft**.
2. On the new draft, click **Send to supplier**. The expected date becomes today + the supplier's lead time.
3. Click **Receive delivery**, lower the number (say 10 of 30) and confirm. The status becomes *Partly
   received*, and *Stock received* shows a `+10` ledger row. Receive the rest later.
4. **Sales orders → New order**: pick a customer, a warehouse and a product, place it. The *Stock movements*
   section shows the `Sale` row straight away.
5. **Mark as fulfilled**, then **Refund**. With *Put the items back in stock* ticked, a `Return` row appears.
6. Open the product: its history now links to the order and the purchase order.
7. Sign out and use the **Staff** demo button. Staff can receive deliveries and sell, but not create purchase
   orders, cancel or refund.

---

## 2. The big picture: two lifecycles

```
Purchase order                                 Sales order

draft ──submit──▶ ordered ──receive──▶ received          ┌──pay──▶ paid ──fulfil──▶ fulfilled ──refund──▶ refunded
  │                  │  ▲                               pending ─┘    │                          (stock back if restocked)
  │                  ▼  │ receive                          │          │
  │          partially_received                            └─cancel───┴──▶ cancelled (stock back)
  └──cancel──────────┴──▶ cancelled (only while nothing has arrived)
```

Each arrow is **one POST request**, for example `POST /api/orders/12/fulfil`. Each one goes through the same
layers as M2:

```
Route ──▶ Controller ──▶ Gate::authorize (Policy) ──▶ validate ──▶ Service ──▶ InventoryService ──▶ MySQL
                                                                     │
                                                  lock the order row, check its status, change it
```

Where stock changes:

| Step | Ledger row | Direction |
|---|---|---|
| Receive a delivery | `receipt` | + |
| Place a sales order | `sale` | − |
| Cancel a sales order | `return` (note "Order cancelled") | + |
| Refund with restock | `return` (note "Order refunded") | + |
| Everything else (submit, pay, fulfil, cancel a PO, refund without restock) | none | |

---

## 3. The status rules live on the enums

Each status enum knows which steps are allowed from it ([`PurchaseOrderStatus`](../backend/app/Enums/PurchaseOrderStatus.php),
[`OrderStatus`](../backend/app/Enums/OrderStatus.php)):

```php
// OrderStatus
public function canCancel(): bool
{
    return in_array($this, [self::Pending, self::Paid], true);   // before it ships
}
```

The services ask the enum (`$order->status->canCancel()`), so a rule exists in one place. The frontend uses the
same rules to decide which buttons to show, but the API checks again on every request.

---

## 4. Purchase orders: `PurchaseOrderService`

[`app/Services/PurchaseOrderService.php`](../backend/app/Services/PurchaseOrderService.php)

| Method | Does |
|---|---|
| `create($data, $user)` | Saves a **draft** with its items and total. `PO-1746` is built from the id, so a placeholder number is set first (same trick as transfers). |
| `update($po, $data)` | Drafts only. Replaces the items and recalculates the total. |
| `submit($po)` | draft → ordered, sets `ordered_at`, and `expected_at` = today + lead time if it was left empty. |
| `receive($po, $quantities, $user)` | Records one delivery (see below). |
| `cancel($po)` | Only `draft` or `ordered`. |

### Receiving: partial deliveries, counted once

`$quantities` is "purchase order item id → units that arrived **this time**". Step by step:

1. **Lock the PO row** (`lockForUpdate`) and check its status is `ordered` or `partially_received`. If two
   people click *Receive* at the same moment, the second request waits here, then sees the first one's numbers,
   so the same delivery can't be counted twice.
2. For each line, refuse more than what's still outstanding (`quantity_ordered − quantity_received`), then add
   to `quantity_received`.
3. Add the stock through **`InventoryService::recordMany()`** as `receipt` rows, with the PO as the reference and
   the PO's unit cost. Nothing else is allowed to change stock (PLAN rule 1).
4. Set the status: `received` (and `received_at`) when every line is complete, otherwise `partially_received`.

All four steps run in one `DB::transaction`. If any step fails, nothing is saved.

### Why only drafts can be edited, and only unreceived orders cancelled

Once a PO is sent, the supplier has the list; changing it in our system wouldn't change what arrives. Once
anything has arrived, there are `receipt` rows in the ledger, and the ledger is append-only, so "cancelling"
would leave the stock and the PO disagreeing.

---

## 5. Sales orders: `OrderService`

[`app/Services/OrderService.php`](../backend/app/Services/OrderService.php). The simulator in M4 will place
its orders through this same class.

### `place()`: stock is taken when the order is placed

PLAN rule 2: stock is deducted when the order is **placed**, not when it ships. Otherwise two customers could
both buy the last unit, and you'd only find out when packing.

1. Merge duplicate lines (product id → total quantity).
2. Create the order (`SP-24034`) with status `paid`, or `pending` when payment hasn't arrived yet.
3. For each line, **copy the product's current `sell_price` and `cost_price`** onto the order item. A price change
   next month must not rewrite this month's revenue and profit.
4. Calculate subtotal, shipping and total in cents (see section 9).
5. Take the stock: `InventoryService::recordMany()` with negative changes and type `sale`. If any line is short,
   `InsufficientStockException` rolls back **the whole order**, including the order row from step 2. The API
   answers 422 "Not enough stock: … has 2 in CEB-01".

The browser never sends a price. [`OrderRequest`](../backend/app/Http/Requests/OrderRequest.php) only accepts
product ids and quantities, so nobody can buy something for ₱0.01 by editing the request.

### Shipping

[`SalesChannel::shippingFeeCents()`](../backend/app/Enums/SalesChannel.php): web shop free from 50.00 (else 4.99),
marketplace 2.99, in store 0. The seeder now calls the same method, so old and new orders follow one rule.

### After placing

| Method | From → to | Stock |
|---|---|---|
| `markPaid` | pending → paid | — |
| `fulfil` | paid → fulfilled (`fulfilled_at`) | — (it already left at placement) |
| `cancel` | pending/paid → cancelled (`cancelled_at`) | every unit goes back (`return`) |
| `refund($restock)` | fulfilled → refunded (`refunded_at`), only within 30 days of `fulfilled_at` | back only if `$restock`; a damaged return can't be sold again |

Each one first **locks the order row and re-checks the status** (`lockAndCheck`). Two clicks on *Cancel* can't
both return the stock: the second waits, then sees `cancelled` and gets a 422.
Refund also checks the date: `Order::REFUND_WINDOW_DAYS` (30) after `fulfilled_at`, the API answers 422 and the
Refund button disappears (the detail page shows "Refundable until …" while it can still be used).

**Cancel or refund?** Cancel is before shipping (the goods never left). Refund is after (the customer sends them
back). That's why each is only allowed from its own statuses.

---

## 6. `InventoryService::recordMany()`

[`InventoryService.php`](../backend/app/Services/InventoryService.php). Orders and deliveries change several
products in one warehouse at once, so M3 adds one method next to `record()`:

```php
public function recordMany(int $warehouseId, array $changes /* product_id => +/- */, MovementType $type, ...): void
{
    ksort($changes);                       // always lock in product id order
    DB::transaction(function () {
        foreach (...) $levels[$id] = $this->lock($id, $warehouseId);    // 1. lock every row first
        foreach (...) $this->apply($levels[$id], $change, ...);         // 2. check + write each
    });
}
```

- **Lock in a fixed order** (product id), the same as transfers do. Two orders for the same two products then
  wait for each other instead of deadlocking (A holds product 1 and wants 2, while B holds 2 and wants 1).
- **All or nothing**: an exception on the third line undoes the first two.
- It runs inside the caller's transaction. Laravel nests transactions with savepoints, so the order row and the
  stock rows are saved or rolled back together.

---

## 7. Reorder suggestions (low-stock detection)

[`app/Queries/ReorderSuggestions.php`](../backend/app/Queries/ReorderSuggestions.php), a query class like
`WarehouseStockSummary`, because it joins five tables. A stock row is suggested when:

- `quantity <= reorder_point` (the same rule as *Needs reordering*),
- it has a `reorder_qty` (how many to buy) and the product has a default supplier,
- the product is **active** and not deleted. This is where *inactive* starts to matter: you stop reordering
  what you've stopped selling,
- **no open purchase order** (draft, ordered, partly received) already covers that product for that warehouse,
  so the same shortage isn't ordered twice. That's a `WHERE NOT EXISTS (...)` subquery.

The rows are grouped per supplier + warehouse, because one PO goes to one supplier and arrives at one warehouse.
**Create draft** simply posts the group to `POST /purchase-orders`, the same endpoint the form uses.

On a freshly seeded database there are only a few suggestions: the seeder already raised a PO for most low
products. As stock sells (new orders, M4's simulator), more appear.

---

## 8. The API

| Method & URL | Does | Who |
|---|---|---|
| `GET /purchase-orders?search=&status=open\|draft\|…&warehouse_id=&supplier_id=` | List, newest first, with units ordered / received | everyone |
| `GET /purchase-orders/{id}` | One PO with items and its ledger rows | everyone |
| `POST /purchase-orders`, `PUT /purchase-orders/{id}` | Create a draft / edit a draft | admin, manager |
| `POST /purchase-orders/{id}/submit` | draft → ordered | admin, manager |
| `POST /purchase-orders/{id}/receive` `{items: [{id, quantity}]}` | Record a delivery | everyone |
| `POST /purchase-orders/{id}/cancel` | Cancel (nothing received yet) | admin, manager |
| `GET /reorder-suggestions?warehouse_id=` | Low stock grouped per supplier + warehouse | admin, manager |
| `GET /orders?search=&status=&warehouse_id=&channel=` | List, newest first | everyone |
| `GET /orders/{id}` | One order with items, profit and its ledger rows | everyone |
| `POST /orders` `{customer_id, warehouse_id, channel, paid, items: [{product_id, quantity}]}` | Place an order | everyone |
| `POST /orders/{id}/pay`, `/fulfil` | pending → paid, paid → fulfilled | everyone |
| `POST /orders/{id}/cancel`, `/refund` `{restock}` | Stock back (refund: optional) | admin, manager |
| `GET /customers?search=` | 8 matches, for the customer picker | everyone |

Why a separate POST per step instead of `PATCH {status: 'fulfilled'}`? Each step has its own permission, its own
rule and its own side effect (stock, timestamps). A generic status update would have to re-check all of them
in one place, and would let a client try jumps like `draft → received`.

A step that isn't allowed from the current status returns **422** with the message under the key `status`
(for example *"Only fulfilled orders can be refunded. Cancel it instead."*).

---

## 9. Money in cents

[`app/Support/Money.php`](../backend/app/Support/Money.php). Prices are strings like `"12.50"`. In floating point,
`0.1 + 0.2` is `0.30000000000000004`, so totals are calculated in whole cents and turned back into a string at
the end:

```php
Money::toCents('12.50')   // 1250
Money::fromCents(13730)   // "137.30"
```

(PHP's `bcmath` extension would also work, but it isn't installed in this image, and cents are enough here.)

---

## 10. Who can do what

| | Staff | Manager | Admin |
|---|:-:|:-:|:-:|
| View orders and purchase orders | ✓ | ✓ | ✓ |
| Receive deliveries | ✓ | ✓ | ✓ |
| Place orders, mark paid, fulfil | ✓ | ✓ | ✓ |
| Create / edit / send / cancel purchase orders, see suggestions | | ✓ | ✓ |
| Cancel and refund orders | | ✓ | ✓ |

The idea: everyday warehouse and shop work is open to everyone; spending money (buying) and giving money back
(cancel, refund) is for managers. The policies are [`PurchaseOrderPolicy`](../backend/app/Policies/PurchaseOrderPolicy.php)
and [`OrderPolicy`](../backend/app/Policies/OrderPolicy.php). `GET /api/user` gained four `can` flags:
`manage_purchasing`, `receive_stock`, `place_orders`, `cancel_orders`.

---

## 11. Frontend

### New folders

```
src/
├── api/purchasing.ts           usePurchaseOrders, usePurchaseOrder, useReorderSuggestions,
│                               useSavePurchaseOrder, usePurchaseOrderStep, useReceivePurchaseOrder
├── api/orders.ts               useOrders, useOrder, useCustomers, usePlaceOrder, useOrderStep
├── components/LedgerTable.tsx  the ledger rows one order / PO caused
├── components/Stat.tsx         the summary boxes (moved out of the product page)
├── lib/orderLabels.ts          status and channel labels
└── pages/
    ├── purchasing/             PurchasingLayout (tabs), PurchaseOrdersPage, PurchaseOrderDetailPage,
    │                           PurchaseOrderFormPage, ReceiveDialog, ReorderSuggestionsPage
    └── orders/                 OrdersPage, OrderDetailPage, RefundDialog, NewOrderPage, CustomerPicker
```

### One hook for several steps

The steps that take no input share one mutation:

```ts
const step = useOrderStep()
step.mutate({ id: order.id, step: 'fulfil' })     // POST /orders/12/fulfil
step.variables?.step                              // which step is running (to show "Saving…" on the right button)
```

`variables` is whatever you passed to `mutate`, kept by TanStack Query while the request runs and after it
fails. That's how one hook can show the spinner and the error on the right button.

### Reused pieces

- **`ProductPicker`** got two options. `allowEmpty` (purchase orders): out-of-stock products are exactly what
  you buy, so they aren't disabled. `activeOnly` (new order): inactive products are shown but disabled, with the
  reason.
- **`invalidateStock`** now also refreshes orders, purchase orders and suggestions, since selling or receiving
  changes both.
- **Movement history links**: on a product page, `SP-…` and `PO-…` in the *Reference* column now open the order
  or purchase order.
- **`formatDate`** for date-only values like `expected_at` (`"2026-11-30"`). `new Date("2026-11-30")` means
  midnight UTC, which is still the 29th in some time zones, so the parts are passed separately.

---

## 12. Tests

23 new tests (100 in total).

| File | Proves |
|---|---|
| [`PurchaseOrderApiTest`](../backend/tests/Feature/PurchaseOrderApiTest.php) (11) | Drafts get a number and a total (in cents); staff can view and receive but not create; drafts are editable until sent; expected date from lead time; partial deliveries each add `receipt` rows at the PO's cost; over-receiving is refused and changes nothing; status rules for receive and cancel; the detail shows the lines and their receipt rows; suggestions grouped per supplier, skipping products on an open PO and inactive ones; the `open` filter |
| [`OrderApiTest`](../backend/tests/Feature/OrderApiTest.php) (10) | Placing takes stock and copies prices (subtotal, shipping, profit); shipping per channel; a short line rolls back the whole order; inactive products can't be sold; prices in the request are ignored and later price changes don't rewrite the order; pending → paid → fulfilled; cancelling returns stock exactly once; refunds with and without restocking; the 30-day refund window; list filters and customer search; the new `can` flags |
| [`CatalogApiTest`](../backend/tests/Feature/CatalogApiTest.php) (+2), [`StockApiTest`](../backend/tests/Feature/StockApiTest.php) | Gaps from M2 found by checking every route has a test: creating suppliers (managers only, lead time validated), editing warehouses (admins only), and the transfer detail endpoint |

The stock tests end with `assertLedgerMatches()`, so every path (receive, sell, cancel, refund) is proven to keep
`stock_levels` equal to the sum of the ledger.

---

## 13. Deliberately left for later

| Not in M3 | Why / when |
|---|---|
| Partial refunds (some items of an order) | Full refunds cover the demo; partial ones need per-item refunded quantities |
| Closing a partly received PO short ("the rest won't come") | Today it stays *Partly received*; would need a `closed` status |
| Editing a sent PO / changing an order's items | Real systems do this with credit notes and amendments; out of scope |
| Payments (card, cash) | `paid` is a status here, not a payment record |
| The order simulator, live updates | M4 |
| Revenue and profit charts | M5 (the copied `unit_price` / `unit_cost` are what make them accurate) |

---

## 14. Try it yourself

```bash
# Prove the all-or-nothing order: ask for more than there is on the second line
docker compose exec php php artisan tinker
>>> $s = app(App\Services\OrderService::class);
>>> $s->place(['customer_id' => 1, 'warehouse_id' => 1, 'channel' => 'pos', 'items' => [
...   ['product_id' => 1, 'quantity' => 1], ['product_id' => 2, 'quantity' => 99999]]]);
// InsufficientStockException, and no new order exists:
>>> App\Models\Order::latest('id')->first()->order_number;
```

Exercises:
1. Add a **"Receive all"** shortcut on a PO list row that has one delivery left (hint: the API already accepts
   the full outstanding quantity; the frontend only needs to build the `items` array).
2. Show **"N open purchase orders"** on each supplier in the Suppliers page (hint: `withCount` with a `whereIn`
   on `PurchaseOrderStatus::openValues()`).
3. On the Inventory page, link the *Needs reordering* filter to **Reorder suggestions** for the same warehouse.
