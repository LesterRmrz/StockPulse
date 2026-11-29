<?php

namespace Tests\Feature;

use App\Enums\MovementType;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\StockLevel;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InventoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Sales orders: placing (stock leaves), paying, fulfilling, cancelling and refunding (stock returns). */
class OrderApiTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private User $staff;

    private Warehouse $warehouse;

    private Customer $customer;

    private Product $mouse;

    private Product $cable;

    protected function setUp(): void
    {
        parent::setUp();

        $this->manager = User::factory()->manager()->create();
        $this->staff = User::factory()->create();
        $this->warehouse = Warehouse::factory()->create();
        $this->customer = Customer::factory()->create();
        $this->mouse = Product::factory()->create(['sell_price' => '20.00', 'cost_price' => '10.00']);
        $this->cable = Product::factory()->create(['sell_price' => '5.00', 'cost_price' => '2.00']);

        // 10 of each on the shelf, recorded in the ledger like real stock
        foreach ([$this->mouse, $this->cable] as $product) {
            StockLevel::factory()->create(['product_id' => $product->id, 'warehouse_id' => $this->warehouse->id, 'quantity' => 0]);
            app(InventoryService::class)->record($product->id, $this->warehouse->id, 10, MovementType::Adjustment, null, 'Opening stock');
        }
    }

    private function place(array $items, array $overrides = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->staff)->postJson('/api/orders', [
            'customer_id' => $this->customer->id,
            'warehouse_id' => $this->warehouse->id,
            'channel' => 'web',
            'items' => array_map(fn ($line) => ['product_id' => $line[0]->id, 'quantity' => $line[1]], $items),
            ...$overrides,
        ]);
    }

    private function stock(Product $product): int
    {
        return StockLevel::where(['product_id' => $product->id, 'warehouse_id' => $this->warehouse->id])->value('quantity');
    }

    public function test_placing_an_order_takes_the_stock_and_copies_the_prices(): void
    {
        $response = $this->place([[$this->mouse, 2], [$this->cable, 3]])
            ->assertCreated()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.order_number', fn ($number) => str_starts_with($number, 'SP-'))
            ->assertJsonPath('data.subtotal', '55.00') // 2 x 20 + 3 x 5
            ->assertJsonPath('data.shipping_fee', '0.00') // web orders from 50 ship free
            ->assertJsonPath('data.total', '55.00')
            ->assertJsonPath('data.gross_profit', '29.00'); // 2 x (20-10) + 3 x (5-2)

        $this->assertSame(8, $this->stock($this->mouse));
        $this->assertSame(7, $this->stock($this->cable));

        // One "sale" row per product, linked to the order, at the cost of the day
        $sales = StockMovement::where('type', 'sale')->where('reference_id', $response->json('data.id'))->get();
        $this->assertCount(2, $sales);
        $this->assertSame(-2, $sales->firstWhere('product_id', $this->mouse->id)->quantity_change);
        $this->assertLedgerMatches();
    }

    public function test_shipping_depends_on_the_channel(): void
    {
        $this->place([[$this->mouse, 1]])->assertJsonPath('data.total', '24.99'); // web under 50: 4.99
        $this->place([[$this->mouse, 1]], ['channel' => 'marketplace'])->assertJsonPath('data.shipping_fee', '2.99');
        $this->place([[$this->mouse, 1]], ['channel' => 'pos'])->assertJsonPath('data.shipping_fee', '0.00');
    }

    public function test_an_order_for_more_than_is_in_stock_is_refused_and_nothing_is_written(): void
    {
        // The cable line is fine, the mouse line isn't: the whole order is rolled back
        $this->place([[$this->cable, 1], [$this->mouse, 11]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('quantity');

        $this->assertSame(0, Order::count());
        $this->assertSame(10, $this->stock($this->cable));
        $this->assertSame(0, StockMovement::where('type', 'sale')->count());
        $this->assertLedgerMatches();
    }

    public function test_inactive_products_cannot_be_sold_and_prices_cannot_be_sent(): void
    {
        $this->mouse->update(['is_active' => false]);
        $this->place([[$this->mouse, 1]])->assertUnprocessable()->assertJsonValidationErrors('items.0.product_id');

        // A price in the request is ignored: the product's price is used
        $id = $this->actingAs($this->staff)->postJson('/api/orders', [
            'customer_id' => $this->customer->id,
            'warehouse_id' => $this->warehouse->id,
            'channel' => 'pos',
            'items' => [['product_id' => $this->cable->id, 'quantity' => 1, 'unit_price' => '0.01']],
        ])->assertCreated()->assertJsonPath('data.items.0.unit_price', '5.00')->json('data.id');

        // ...and a later price change doesn't rewrite the order
        $this->cable->update(['sell_price' => '9.00']);
        $this->actingAs($this->staff)->getJson("/api/orders/{$id}")->assertJsonPath('data.items.0.unit_price', '5.00');
    }

    public function test_a_pending_order_is_paid_then_fulfilled(): void
    {
        $id = $this->place([[$this->mouse, 1]], ['paid' => false])->assertJsonPath('data.status', 'pending')->json('data.id');

        // Can't ship what isn't paid for
        $this->actingAs($this->staff)->postJson("/api/orders/{$id}/fulfil")->assertUnprocessable()->assertJsonValidationErrors('status');

        $this->actingAs($this->staff)->postJson("/api/orders/{$id}/pay")->assertOk()->assertJsonPath('data.status', 'paid');
        $this->actingAs($this->staff)->postJson("/api/orders/{$id}/fulfil")
            ->assertOk()
            ->assertJsonPath('data.status', 'fulfilled')
            ->assertJsonPath('data.fulfilled_at', fn ($at) => $at !== null);
    }

    public function test_cancelling_puts_the_stock_back_once(): void
    {
        $id = $this->place([[$this->mouse, 3]])->json('data.id');
        $this->assertSame(7, $this->stock($this->mouse));

        $this->actingAs($this->staff)->postJson("/api/orders/{$id}/cancel")->assertForbidden();
        $this->actingAs($this->manager)->postJson("/api/orders/{$id}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');
        $this->assertSame(10, $this->stock($this->mouse));

        // A second cancel is refused, so the stock can't come back twice
        $this->actingAs($this->manager)->postJson("/api/orders/{$id}/cancel")->assertUnprocessable();
        $this->assertSame(10, $this->stock($this->mouse));
        $this->assertSame(1, StockMovement::where('type', 'return')->count());
        $this->assertLedgerMatches();
    }

    public function test_a_shipped_order_is_refunded_with_or_without_restocking(): void
    {
        $restocked = $this->place([[$this->mouse, 2]])->json('data.id');
        $damaged = $this->place([[$this->mouse, 1]])->json('data.id');

        // Not shipped yet: that's a cancel, not a refund
        $this->actingAs($this->manager)->postJson("/api/orders/{$restocked}/refund", ['restock' => true])->assertUnprocessable();

        foreach ([$restocked, $damaged] as $id) {
            $this->actingAs($this->staff)->postJson("/api/orders/{$id}/fulfil")->assertOk();
        }
        $this->assertSame(7, $this->stock($this->mouse));

        $this->actingAs($this->manager)->postJson("/api/orders/{$restocked}/refund", ['restock' => true])
            ->assertOk()
            ->assertJsonPath('data.status', 'refunded');
        $this->assertSame(9, $this->stock($this->mouse)); // back on the shelf

        $this->actingAs($this->manager)->postJson("/api/orders/{$damaged}/refund", ['restock' => false])->assertOk();
        $this->assertSame(9, $this->stock($this->mouse)); // damaged: money back, no stock back

        $this->assertLedgerMatches();
    }

    public function test_refunds_close_30_days_after_shipping(): void
    {
        $id = $this->place([[$this->mouse, 1]])->json('data.id');
        $this->actingAs($this->staff)->postJson("/api/orders/{$id}/fulfil")->assertOk();

        $this->actingAs($this->manager)->getJson("/api/orders/{$id}")
            ->assertJsonPath('data.refundable_until', Order::find($id)->fulfilled_at->addDays(30)->toJSON());

        // Day 31: too late, and no stock comes back
        $this->travel(31)->days();
        $this->actingAs($this->manager)->postJson("/api/orders/{$id}/refund", ['restock' => true])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');
        $this->assertSame('fulfilled', Order::find($id)->status->value);
        $this->assertSame(9, $this->stock($this->mouse));

        // Day 29: still allowed
        $this->travel(-2)->days();
        $this->actingAs($this->manager)->postJson("/api/orders/{$id}/refund", ['restock' => true])->assertOk();
        $this->assertSame(10, $this->stock($this->mouse));
        $this->assertLedgerMatches();
    }

    public function test_the_list_filters_by_status_and_searches_customers(): void
    {
        $this->place([[$this->mouse, 1]]);
        $this->place([[$this->mouse, 1]], ['paid' => false]);

        $this->actingAs($this->staff)->getJson('/api/orders?status=pending')->assertJsonCount(1, 'data');
        $this->actingAs($this->staff)->getJson('/api/orders?search='.urlencode($this->customer->name))
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.units', 1);
        $this->actingAs($this->staff)->getJson('/api/customers?search='.urlencode($this->customer->name))
            ->assertJsonPath('data.0.id', $this->customer->id);
    }

    public function test_the_current_user_says_what_they_may_do_with_orders(): void
    {
        $this->actingAs($this->staff)->getJson('/api/user')
            ->assertJsonPath('data.can.place_orders', true)
            ->assertJsonPath('data.can.receive_stock', true)
            ->assertJsonPath('data.can.cancel_orders', false)
            ->assertJsonPath('data.can.manage_purchasing', false);

        $this->actingAs($this->manager)->getJson('/api/user')
            ->assertJsonPath('data.can.cancel_orders', true)
            ->assertJsonPath('data.can.manage_purchasing', true);
    }
}
