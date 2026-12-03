<?php

namespace Tests\Feature;

use App\Enums\MovementType;
use App\Events\LowStockDetected;
use App\Events\OrderPlaced;
use App\Events\OrderStatusChanged;
use App\Events\StockLevelChanged;
use App\Models\Customer;
use App\Models\Product;
use App\Models\StockLevel;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InventoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/** Which real-time events are sent, when, and who may listen to them. */
class BroadcastTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    private Warehouse $warehouse;

    private Product $lamp;

    protected function setUp(): void
    {
        parent::setUp();

        $this->staff = User::factory()->create();
        $this->warehouse = Warehouse::factory()->create();
        $this->lamp = Product::factory()->create();
        StockLevel::factory()->create(['product_id' => $this->lamp->id, 'warehouse_id' => $this->warehouse->id, 'quantity' => 0, 'reorder_point' => 9]);
        app(InventoryService::class)->record($this->lamp->id, $this->warehouse->id, 12, MovementType::Adjustment, null, 'Opening stock');
    }

    private function order(int $quantity)
    {
        return $this->actingAs($this->staff)->postJson('/api/orders', [
            'customer_id' => Customer::factory()->create()->id,
            'warehouse_id' => $this->warehouse->id,
            'channel' => 'web',
            'items' => [['product_id' => $this->lamp->id, 'quantity' => $quantity]],
        ]);
    }

    private function sell(int $quantity): void
    {
        app(InventoryService::class)->record($this->lamp->id, $this->warehouse->id, -$quantity, MovementType::Sale);
    }

    public function test_placing_an_order_announces_the_order_and_the_stock_it_took(): void
    {
        Event::fake([OrderPlaced::class, StockLevelChanged::class, OrderStatusChanged::class]);

        $id = $this->order(2)->assertCreated()->json('data.id');
        $this->actingAs($this->staff)->postJson("/api/orders/{$id}/fulfil")->assertOk();

        Event::assertDispatchedTimes(OrderPlaced::class, 1);
        Event::assertDispatched(StockLevelChanged::class, fn ($event) => $event->movement->quantity_change === -2);
        Event::assertDispatched(OrderStatusChanged::class, fn ($event) => $event->order->status->value === 'fulfilled');
    }

    public function test_an_order_that_rolls_back_announces_nothing(): void
    {
        // A second product with only 1 on the shelf. Its id is higher, so the lamp
        // line is applied (and its StockLevelChanged dispatched) BEFORE the cable
        // line fails and rolls everything back.
        $cable = Product::factory()->create();
        StockLevel::factory()->create(['product_id' => $cable->id, 'warehouse_id' => $this->warehouse->id, 'quantity' => 0]);
        app(InventoryService::class)->record($cable->id, $this->warehouse->id, 1, MovementType::Adjustment, null, 'Opening stock');
        Event::fake([OrderPlaced::class, StockLevelChanged::class]);

        $this->actingAs($this->staff)->postJson('/api/orders', [
            'customer_id' => Customer::factory()->create()->id,
            'warehouse_id' => $this->warehouse->id,
            'channel' => 'web',
            'items' => [['product_id' => $this->lamp->id, 'quantity' => 1], ['product_id' => $cable->id, 'quantity' => 5]],
        ])->assertUnprocessable();

        // The lamp's event was held until the commit (ShouldDispatchAfterCommit), which never came
        Event::assertNotDispatched(OrderPlaced::class);
        Event::assertNotDispatched(StockLevelChanged::class);
    }

    public function test_low_stock_is_announced_once_per_step_down(): void
    {
        Event::fake([LowStockDetected::class]);

        $this->sell(2); // 10: still ok (reorder point 9)
        $this->sell(1); // 9: low
        $this->sell(1); // 8: still low, no second alert
        $this->sell(5); // 3: critical (a third of 9)
        $this->sell(3); // 0: out

        Event::assertDispatchedTimes(LowStockDetected::class, 3);
        $statuses = Event::dispatched(LowStockDetected::class)->map(fn ($args) => $args[0]->status->value)->all();
        $this->assertSame(['low', 'critical', 'out'], $statuses);
    }

    public function test_the_stock_event_carries_what_the_screen_needs(): void
    {
        $id = $this->order(4)->json('data.id');
        $movement = StockMovement::where('type', 'sale')->sole();

        $payload = (new StockLevelChanged($movement))->broadcastWith();

        $this->assertSame('sale', $payload['type']);
        $this->assertSame(-4, $payload['quantity_change']);
        $this->assertSame(8, $payload['quantity_after']);
        $this->assertSame('low', $payload['status']); // 8 is at or below the reorder point of 9
        $this->assertSame('SP-'.(10000 + $id), $payload['reference']['label']);
        $this->assertSame(['private-warehouse.'.$this->warehouse->id], collect((new StockLevelChanged($movement))->broadcastOn())->map->name->all());
    }

    public function test_only_signed_in_users_may_join_the_private_channels(): void
    {
        // Tests normally broadcast to the "null" driver, which signs nothing.
        // Switch to Reverb (no server needed: signing happens in Laravel) and
        // register the channel rules on it.
        config(['broadcasting.default' => 'reverb']);
        require base_path('routes/channels.php');

        $join = fn (string $channel) => $this->postJson('/api/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => $channel]);

        $join('private-dashboard')->assertUnauthorized();

        $this->actingAs($this->staff);
        $join('private-dashboard')->assertOk()->assertJsonStructure(['auth']);
        $join('private-warehouse.'.$this->warehouse->id)->assertOk()->assertJsonStructure(['auth']);
        $join('private-warehouse.999999')->assertForbidden(); // no such warehouse
    }
}
