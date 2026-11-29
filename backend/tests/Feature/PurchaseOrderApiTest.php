<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\StockLevel;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Purchase orders: draft -> ordered -> partially received -> received, and reorder suggestions. */
class PurchaseOrderApiTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private User $staff;

    private Warehouse $warehouse;

    private Supplier $supplier;

    private Product $lamp;

    private Product $cable;

    protected function setUp(): void
    {
        parent::setUp();

        $this->manager = User::factory()->manager()->create();
        $this->staff = User::factory()->create();
        $this->warehouse = Warehouse::factory()->create();
        $this->supplier = Supplier::factory()->create(['lead_time_days' => 5]);
        $this->lamp = Product::factory()->create(['default_supplier_id' => $this->supplier->id, 'cost_price' => '12.50']);
        $this->cable = Product::factory()->create(['default_supplier_id' => $this->supplier->id, 'cost_price' => '4.10']);

        // Empty shelves (0 = no ledger rows needed), below the reorder point of 10
        foreach ([$this->lamp, $this->cable] as $product) {
            StockLevel::factory()->create([
                'product_id' => $product->id,
                'warehouse_id' => $this->warehouse->id,
                'quantity' => 0,
                'reorder_point' => 10,
                'reorder_qty' => 30,
            ]);
        }
    }

    private function payload(array $overrides = []): array
    {
        return [
            'supplier_id' => $this->supplier->id,
            'warehouse_id' => $this->warehouse->id,
            'items' => [
                ['product_id' => $this->lamp->id, 'quantity' => 10, 'unit_cost' => '12.50'],
                ['product_id' => $this->cable->id, 'quantity' => 3, 'unit_cost' => '4.10'],
            ],
            ...$overrides,
        ];
    }

    /** Creates a PO as the manager and sends it to the supplier. */
    private function orderedPo(): PurchaseOrder
    {
        $id = $this->actingAs($this->manager)->postJson('/api/purchase-orders', $this->payload())->json('data.id');
        $this->actingAs($this->manager)->postJson("/api/purchase-orders/{$id}/submit")->assertOk();

        return PurchaseOrder::findOrFail($id);
    }

    private function receive(PurchaseOrder $po, array $quantitiesByProduct, ?User $as = null)
    {
        $items = $po->items()->get()->map(fn ($item) => [
            'id' => $item->id,
            'quantity' => $quantitiesByProduct[$item->product_id] ?? 0,
        ])->all();

        return $this->actingAs($as ?? $this->staff)->postJson("/api/purchase-orders/{$po->id}/receive", ['items' => $items]);
    }

    private function stock(Product $product): int
    {
        return StockLevel::where(['product_id' => $product->id, 'warehouse_id' => $this->warehouse->id])->value('quantity');
    }

    public function test_a_manager_creates_a_draft_with_a_number_and_a_total(): void
    {
        $this->actingAs($this->manager)->postJson('/api/purchase-orders', $this->payload())
            ->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.po_number', fn ($number) => str_starts_with($number, 'PO-'))
            // 10 x 12.50 + 3 x 4.10, calculated in cents (no float rounding)
            ->assertJsonPath('data.total', '137.30')
            ->assertJsonCount(2, 'data.items');

        // A draft doesn't touch stock
        $this->assertSame(0, $this->stock($this->lamp));
    }

    public function test_staff_can_view_but_not_create_purchase_orders(): void
    {
        $this->actingAs($this->staff)->getJson('/api/purchase-orders')->assertOk();
        $this->actingAs($this->staff)->postJson('/api/purchase-orders', $this->payload())->assertForbidden();
        $this->actingAs($this->staff)->getJson('/api/reorder-suggestions')->assertForbidden();
    }

    public function test_a_draft_can_be_edited_until_it_is_sent_to_the_supplier(): void
    {
        $id = $this->actingAs($this->manager)->postJson('/api/purchase-orders', $this->payload())->json('data.id');

        $this->actingAs($this->manager)
            ->putJson("/api/purchase-orders/{$id}", $this->payload(['items' => [['product_id' => $this->lamp->id, 'quantity' => 2, 'unit_cost' => '11.00']]]))
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.total', '22.00');

        // Sending it sets the dates; with no expected date, it's today + the supplier's lead time
        $this->actingAs($this->manager)->postJson("/api/purchase-orders/{$id}/submit")
            ->assertOk()
            ->assertJsonPath('data.status', 'ordered')
            ->assertJsonPath('data.expected_at', now()->addDays(5)->toDateString());

        $this->actingAs($this->manager)->putJson("/api/purchase-orders/{$id}", $this->payload())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');
    }

    public function test_the_detail_page_shows_the_lines_and_the_stock_they_brought_in(): void
    {
        $po = $this->orderedPo();
        $this->receive($po, [$this->lamp->id => 4])->assertOk();

        // Staff can read purchase orders even though they can't create them
        $this->actingAs($this->staff)->getJson("/api/purchase-orders/{$po->id}")
            ->assertOk()
            ->assertJsonPath('data.supplier.name', $this->supplier->name)
            ->assertJsonCount(2, 'data.items')
            ->assertJsonCount(1, 'data.movements') // one receipt row: the lamps
            ->assertJsonPath('data.movements.0.type', 'receipt')
            ->assertJsonPath('data.movements.0.quantity_change', 4)
            ->assertJsonPath('data.movements.0.product.id', $this->lamp->id);
    }

    public function test_deliveries_can_arrive_in_parts_and_each_one_adds_stock(): void
    {
        $po = $this->orderedPo();

        // First truck: 4 of the 10 lamps, no cables yet
        $this->receive($po, [$this->lamp->id => 4])
            ->assertOk()
            ->assertJsonPath('data.status', 'partially_received')
            ->assertJsonPath('data.received_at', null);
        $this->assertSame(4, $this->stock($this->lamp));

        // Second truck: the rest
        $this->receive($po, [$this->lamp->id => 6, $this->cable->id => 3])
            ->assertOk()
            ->assertJsonPath('data.status', 'received')
            ->assertJsonPath('data.received_at', fn ($at) => $at !== null);
        $this->assertSame(10, $this->stock($this->lamp));
        $this->assertSame(3, $this->stock($this->cable));

        // Every delivery is a "receipt" in the ledger, pointing back at the PO, at the PO's cost
        $receipts = StockMovement::where('reference_type', 'purchase_order')->where('reference_id', $po->id)->get();
        $this->assertCount(3, $receipts);
        $this->assertTrue($receipts->every(fn ($movement) => $movement->type->value === 'receipt'));
        $this->assertSame('12.50', (string) $receipts->firstWhere('product_id', $this->lamp->id)->unit_cost);
        $this->assertLedgerMatches();
    }

    public function test_more_than_was_ordered_cannot_be_received(): void
    {
        $po = $this->orderedPo();

        $this->receive($po, [$this->lamp->id => 11])->assertUnprocessable()->assertJsonValidationErrors('items');
        $this->receive($po, [])->assertUnprocessable()->assertJsonValidationErrors('items'); // all zero

        $this->assertSame(0, $this->stock($this->lamp));
        $this->assertSame('ordered', $po->fresh()->status->value);
        $this->assertLedgerMatches();
    }

    public function test_drafts_cannot_be_received_and_received_orders_cannot_be_cancelled(): void
    {
        $draftId = $this->actingAs($this->manager)->postJson('/api/purchase-orders', $this->payload())->json('data.id');
        $this->receive(PurchaseOrder::findOrFail($draftId), [$this->lamp->id => 1])->assertUnprocessable();

        $po = $this->orderedPo();
        $this->receive($po, [$this->lamp->id => 1])->assertOk();

        $this->actingAs($this->manager)->postJson("/api/purchase-orders/{$po->id}/cancel")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');
    }

    public function test_an_ordered_purchase_order_can_be_cancelled(): void
    {
        $po = $this->orderedPo();

        $this->actingAs($this->staff)->postJson("/api/purchase-orders/{$po->id}/cancel")->assertForbidden();
        $this->actingAs($this->manager)->postJson("/api/purchase-orders/{$po->id}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $this->receive($po, [$this->lamp->id => 1])->assertUnprocessable();
    }

    public function test_low_stock_is_suggested_once_per_supplier_and_warehouse(): void
    {
        $suggestions = $this->actingAs($this->manager)->getJson('/api/reorder-suggestions')->assertOk()->json('data');

        $this->assertCount(1, $suggestions); // one supplier, one warehouse
        $this->assertSame($this->supplier->id, $suggestions[0]['supplier']['id']);
        $this->assertCount(2, $suggestions[0]['lines']);
        $this->assertSame(30, $suggestions[0]['lines'][0]['suggested_quantity']); // the reorder quantity
        $this->assertSame('498.00', $suggestions[0]['total']); // 30 x 12.50 + 30 x 4.10
    }

    public function test_products_already_on_an_open_purchase_order_or_inactive_are_not_suggested(): void
    {
        // The lamp is already being ordered (a draft counts too)
        $this->actingAs($this->manager)->postJson('/api/purchase-orders', $this->payload([
            'items' => [['product_id' => $this->lamp->id, 'quantity' => 30, 'unit_cost' => '12.50']],
        ]))->assertCreated();

        $lines = $this->actingAs($this->manager)->getJson('/api/reorder-suggestions')->json('data.0.lines');
        $this->assertSame([$this->cable->id], array_column(array_column($lines, 'product'), 'id'));

        // Stopped selling the cable: nothing left to suggest
        $this->cable->update(['is_active' => false]);
        $this->actingAs($this->manager)->getJson('/api/reorder-suggestions')->assertJsonCount(0, 'data');
    }

    public function test_the_list_can_show_only_open_purchase_orders(): void
    {
        $this->orderedPo();
        $cancelled = $this->orderedPo();
        $this->actingAs($this->manager)->postJson("/api/purchase-orders/{$cancelled->id}/cancel")->assertOk();

        $this->actingAs($this->staff)->getJson('/api/purchase-orders')->assertJsonCount(2, 'data');
        $this->actingAs($this->staff)->getJson('/api/purchase-orders?status=open')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.units_ordered', 13);
    }
}
