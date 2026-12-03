<?php

namespace Tests\Feature;

use App\Enums\MovementType;
use App\Enums\OrderStatus;
use App\Enums\SimulatorSpeed;
use App\Events\SimulatorUpdated;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\StockLevel;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InventoryService;
use App\Services\OrderService;
use App\Services\OrderSimulator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/** The order simulator: its controls, and what one tick does. */
class SimulatorTest extends TestCase
{
    use RefreshDatabase;

    private Warehouse $warehouse;

    private Product $lamp;

    protected function setUp(): void
    {
        parent::setUp();

        // Every order is paid, so the tests don't depend on the 8% random pending ones
        config(['stockpulse.simulator.pending_percent' => 0]);

        Customer::factory()->count(3)->create();
        $this->warehouse = Warehouse::factory()->create();
        $this->lamp = Product::factory()->create();
        $this->stock($this->lamp, $this->warehouse, 50);
    }

    private function stock(Product $product, Warehouse $warehouse, int $quantity): void
    {
        StockLevel::factory()->create(['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'quantity' => 0]);
        if ($quantity > 0) {
            app(InventoryService::class)->record($product->id, $warehouse->id, $quantity, MovementType::Adjustment, null, 'Opening stock');
        }
    }

    private function simulator(): OrderSimulator
    {
        return app(OrderSimulator::class);
    }

    public function test_everyone_sees_the_status_but_only_managers_and_admins_control_it(): void
    {
        $staff = User::factory()->create();
        $manager = User::factory()->manager()->create();

        $this->actingAs($staff)->getJson('/api/simulator')
            ->assertOk()
            ->assertJsonPath('data.running', false);
        $this->actingAs($staff)->putJson('/api/simulator', ['running' => true, 'speed' => 'fast'])->assertForbidden();
        $this->actingAs($staff)->getJson('/api/user')->assertJsonPath('data.can.control_simulator', false);

        $this->actingAs($manager)->putJson('/api/simulator', ['running' => true, 'speed' => 'fast'])
            ->assertOk()
            ->assertJsonPath('data.running', true)
            ->assertJsonPath('data.speed', 'fast')
            ->assertJsonPath('data.orders_per_minute', 60);
        $this->actingAs($manager)->getJson('/api/user')->assertJsonPath('data.can.control_simulator', true);

        $this->actingAs($manager)->putJson('/api/simulator', ['running' => false])
            ->assertOk()
            ->assertJsonPath('data.running', false);
    }

    public function test_starting_needs_a_known_speed(): void
    {
        $manager = User::factory()->manager()->create();

        $this->actingAs($manager)->putJson('/api/simulator', ['running' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('speed');
        $this->actingAs($manager)->putJson('/api/simulator', ['running' => true, 'speed' => 'ludicrous'])
            ->assertUnprocessable()->assertJsonValidationErrors('speed');
    }

    public function test_starting_and_stopping_is_announced_to_every_open_page(): void
    {
        Event::fake([SimulatorUpdated::class]);

        $this->simulator()->start(SimulatorSpeed::Slow);
        $this->simulator()->stop();

        Event::assertDispatchedTimes(SimulatorUpdated::class, 2);
        Event::assertDispatched(SimulatorUpdated::class, fn ($event) => $event->status['running'] === false);
    }

    public function test_a_tick_places_an_order_through_the_order_service(): void
    {
        $this->simulator()->start(SimulatorSpeed::Fast); // 60 a minute = exactly one per tick
        $this->simulator()->tick();

        $order = Order::with('items')->sole();
        $this->assertSame($this->simulator()->user()->id, $order->user_id);
        $this->assertSame('Order simulator', $this->simulator()->user()->name);
        $this->assertContains($order->status, [OrderStatus::Paid, OrderStatus::Fulfilled]); // in-store sales ship at once
        $this->assertSame(50 - $order->items->sum('quantity'), StockLevel::where('product_id', $this->lamp->id)->value('quantity'));
        $this->assertLedgerMatches();

        $this->assertSame(1, $this->simulator()->status()['orders_placed']);
    }

    public function test_it_buys_from_a_warehouse_that_has_the_stock(): void
    {
        $empty = Warehouse::factory()->create();
        $this->stock($this->lamp, $empty, 0);

        for ($i = 0; $i < 5; $i++) {
            $this->assertSame($this->warehouse->id, $this->simulator()->placeOne()->warehouse_id);
        }
    }

    public function test_inactive_products_and_warehouses_are_never_sold_from(): void
    {
        $this->lamp->update(['is_active' => false]);
        $this->assertNull($this->simulator()->placeOne());

        $this->lamp->update(['is_active' => true]);
        $this->warehouse->update(['is_active' => false]);
        $this->assertNull($this->simulator()->placeOne());

        $this->assertSame(0, Order::count());
    }

    public function test_nothing_in_stock_is_a_lost_sale(): void
    {
        app(InventoryService::class)->adjust($this->lamp->id, $this->warehouse->id, -50, User::factory()->create(), 'Sold out');
        $this->simulator()->start(SimulatorSpeed::Fast);

        $this->simulator()->tick();

        $this->assertSame(0, Order::count());
        $this->assertSame(1, $this->simulator()->status()['lost_sales']);
    }

    public function test_it_switches_itself_off_after_its_time_is_up(): void
    {
        $this->simulator()->start(SimulatorSpeed::Fast);
        $this->assertTrue($this->simulator()->isRunning());

        $this->travel(31)->minutes();
        $this->simulator()->tick();

        $this->assertFalse($this->simulator()->isRunning());
        $this->assertFalse($this->simulator()->isSwitchedOn()); // the scheduler stops queuing ticks
        $this->assertSame(0, Order::count());
    }

    public function test_nothing_happens_while_it_is_off(): void
    {
        $this->simulator()->tick();

        $this->assertSame(0, Order::count());
    }

    public function test_its_own_orders_are_shipped_and_settled_but_never_a_persons(): void
    {
        $orders = app(OrderService::class);
        $simulator = $this->simulator()->user();
        $person = User::factory()->create();
        $customer = Customer::first()->id;
        $line = ['customer_id' => $customer, 'warehouse_id' => $this->warehouse->id, 'channel' => 'web', 'items' => [['product_id' => $this->lamp->id, 'quantity' => 1]]];

        $paid = $orders->place($line, $simulator);
        $pending = $orders->place([...$line, 'paid' => false], $simulator);
        $persons = $orders->place($line, $person);

        // Not old enough yet: nothing moves
        $this->simulator()->moveOrdersAlong();
        $this->assertSame(OrderStatus::Paid, $paid->fresh()->status);

        $this->travel(3)->minutes();
        $this->simulator()->moveOrdersAlong();

        $this->assertSame(OrderStatus::Fulfilled, $paid->fresh()->status);
        $this->assertContains($pending->fresh()->status, [OrderStatus::Paid, OrderStatus::Cancelled]);
        $this->assertSame(OrderStatus::Paid, $persons->fresh()->status); // a person's order is left alone
        $this->assertLedgerMatches();
    }

    public function test_the_order_page_says_who_placed_it(): void
    {
        $order = $this->simulator()->placeOne();

        $this->actingAs(User::factory()->create())->getJson("/api/orders/{$order->id}")
            ->assertJsonPath('data.placed_by', 'Order simulator');
    }
}
