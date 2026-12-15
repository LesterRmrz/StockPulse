<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\StockLevel;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The HTTP side of adjustments, transfers and reorder settings. */
class StockApiTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    private StockLevel $level;

    protected function setUp(): void
    {
        parent::setUp();

        $this->staff = User::factory()->create(); // the default role is staff
        // Start empty, then add the opening stock through the API, so the
        // ledger has a movement for it and assertLedgerMatches() holds.
        $this->level = StockLevel::factory()->create(['quantity' => 0, 'reorder_point' => 10]);
        // Staff may only adjust stock at the warehouses they work at
        $this->staff->warehouses()->attach($this->level->warehouse_id);
        $this->adjust(['mode' => 'change', 'quantity' => 20, 'reason' => 'Opening stock'])->assertOk();
    }

    private function adjust(array $data)
    {
        return $this->actingAs($this->staff)->postJson('/api/stock-adjustments', [
            'product_id' => $this->level->product_id,
            'warehouse_id' => $this->level->warehouse_id,
            ...$data,
        ]);
    }

    public function test_staff_can_add_or_remove_stock_with_a_reason(): void
    {
        $this->adjust(['mode' => 'change', 'quantity' => -4, 'reason' => 'Water damage'])
            ->assertOk()
            ->assertJsonPath('data.quantity', 16)
            ->assertJsonPath('data.status', 'ok');

        $movement = StockMovement::latest('id')->first();
        $this->assertSame(-4, $movement->quantity_change);
        $this->assertSame('Water damage', $movement->note);
        $this->assertTrue($movement->user->is($this->staff));
        $this->assertLedgerMatches();
    }

    public function test_a_count_sets_the_quantity_to_what_was_counted(): void
    {
        $this->adjust(['mode' => 'count', 'quantity' => 7, 'reason' => 'Cycle count'])
            ->assertOk()
            ->assertJsonPath('data.quantity', 7)
            ->assertJsonPath('data.status', 'low');

        $this->assertSame(-13, StockMovement::latest('id')->value('quantity_change'));
        $this->assertLedgerMatches();
    }

    public function test_removing_more_than_is_in_stock_is_rejected(): void
    {
        $this->adjust(['mode' => 'change', 'quantity' => -25, 'reason' => 'Oops'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('quantity')
            ->assertJsonPath('message', fn ($message) => str_contains($message, 'has 20 in'));

        $this->assertSame(20, $this->level->fresh()->quantity);
    }

    public function test_an_adjustment_needs_an_amount_a_reason_and_an_active_warehouse(): void
    {
        $this->adjust(['mode' => 'change', 'quantity' => 0, 'reason' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['quantity', 'reason']);

        $this->level->warehouse->update(['is_active' => false]);

        $this->adjust(['mode' => 'change', 'quantity' => 1, 'reason' => 'Found one'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('warehouse_id');
    }

    public function test_staff_cannot_adjust_stock_at_a_warehouse_they_do_not_work_at(): void
    {
        // The same product at a second warehouse, where this staff member isn't assigned
        $elsewhere = StockLevel::factory()->create(['product_id' => $this->level->product_id, 'quantity' => 5]);

        $this->actingAs($this->staff)->postJson('/api/stock-adjustments', [
            'product_id' => $elsewhere->product_id,
            'warehouse_id' => $elsewhere->warehouse_id,
            'mode' => 'change',
            'quantity' => 3,
            'reason' => 'Found',
        ])->assertForbidden();

        $this->assertSame(5, $elsewhere->fresh()->quantity);
    }

    public function test_managers_and_admins_can_adjust_stock_at_any_warehouse(): void
    {
        // Neither has a warehouse assigned
        $managersAndAdmins = [User::factory()->manager()->create(), User::factory()->admin()->create()];

        foreach ($managersAndAdmins as $i => $user) {
            $this->actingAs($user)->postJson('/api/stock-adjustments', [
                'product_id' => $this->level->product_id,
                'warehouse_id' => $this->level->warehouse_id,
                'mode' => 'change',
                'quantity' => 3,
                'reason' => 'Found',
            ])->assertOk()->assertJsonPath('data.quantity', 20 + 3 * ($i + 1));

            $this->actingAs($user)->fromSpa()->getJson('/api/user')->assertJsonPath('data.can.adjust_stock', true);
        }

        $this->assertLedgerMatches();
    }

    public function test_the_current_user_may_adjust_stock_only_with_a_warehouse(): void
    {
        $unassigned = User::factory()->create();

        // The frontend uses this to show or hide the Adjust button
        $this->actingAs($unassigned)->fromSpa()->getJson('/api/user')->assertJsonPath('data.can.adjust_stock', false);
        $this->actingAs($this->staff)->fromSpa()->getJson('/api/user')->assertJsonPath('data.can.adjust_stock', true);
    }

    public function test_the_current_user_lists_the_warehouses_where_they_may_adjust_stock(): void
    {
        $elsewhere = Warehouse::factory()->create();
        $manager = User::factory()->manager()->create();

        // Staff: only where they work, so the Adjust button shows on those rows only
        $this->actingAs($this->staff)->fromSpa()->getJson('/api/user')
            ->assertJsonPath('data.can.adjust_stock_warehouse_ids', [$this->level->warehouse_id]);

        // Managers: every warehouse
        $this->actingAs($manager)->fromSpa()->getJson('/api/user')
            ->assertJsonPath('data.can.adjust_stock_warehouse_ids', [$this->level->warehouse_id, $elsewhere->id]);
    }

    public function test_staff_can_transfer_stock_between_warehouses(): void
    {
        $to = Warehouse::factory()->create();

        $response = $this->actingAs($this->staff)->postJson('/api/stock-transfers', [
            'from_warehouse_id' => $this->level->warehouse_id,
            'to_warehouse_id' => $to->id,
            'items' => [['product_id' => $this->level->product_id, 'quantity' => 8]],
            'note' => 'Weekend promo in Cebu',
        ])->assertCreated()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.total_units', 8)
            ->assertJsonPath('data.user', $this->staff->name);

        $this->assertSame(12, $this->level->fresh()->quantity);
        $this->assertSame(8, StockLevel::where('warehouse_id', $to->id)->value('quantity'));
        $this->assertLedgerMatches();

        $this->actingAs($this->staff)->getJson('/api/stock-transfers')
            ->assertJsonPath('data.0.transfer_number', $response->json('data.transfer_number'));

        // The detail lists what was moved, from where to where
        $this->actingAs($this->staff)->getJson('/api/stock-transfers/'.$response->json('data.id'))
            ->assertOk()
            ->assertJsonPath('data.to.id', $to->id)
            ->assertJsonPath('data.items.0.product.id', $this->level->product_id)
            ->assertJsonPath('data.items.0.quantity', 8);
    }

    public function test_staff_cannot_send_stock_from_a_warehouse_they_do_not_work_at(): void
    {
        // The same product at a second warehouse, where this staff member isn't assigned.
        // Empty, so the ledger still matches; the refusal comes before any stock check.
        $elsewhere = StockLevel::factory()->create(['product_id' => $this->level->product_id, 'quantity' => 0]);

        // Sending from there is refused, even to a warehouse they do work at
        $this->actingAs($this->staff)->postJson('/api/stock-transfers', [
            'from_warehouse_id' => $elsewhere->warehouse_id,
            'to_warehouse_id' => $this->level->warehouse_id,
            'items' => [['product_id' => $this->level->product_id, 'quantity' => 2]],
        ])->assertForbidden();

        $this->assertSame(0, $elsewhere->fresh()->quantity);
        $this->assertSame(20, $this->level->fresh()->quantity);

        // The other way round is fine: the destination can be any warehouse
        $this->actingAs($this->staff)->postJson('/api/stock-transfers', [
            'from_warehouse_id' => $this->level->warehouse_id,
            'to_warehouse_id' => $elsewhere->warehouse_id,
            'items' => [['product_id' => $this->level->product_id, 'quantity' => 2]],
        ])->assertCreated();

        $this->assertSame(2, $elsewhere->fresh()->quantity);
        $this->assertSame(18, $this->level->fresh()->quantity);
        $this->assertLedgerMatches();
    }

    public function test_managers_and_admins_can_send_stock_from_any_warehouse(): void
    {
        $to = Warehouse::factory()->create();

        // Neither has a warehouse assigned
        foreach ([User::factory()->manager()->create(), User::factory()->admin()->create()] as $user) {
            $this->actingAs($user)->postJson('/api/stock-transfers', [
                'from_warehouse_id' => $this->level->warehouse_id,
                'to_warehouse_id' => $to->id,
                'items' => [['product_id' => $this->level->product_id, 'quantity' => 3]],
            ])->assertCreated();
        }

        $this->assertSame(14, $this->level->fresh()->quantity);
        $this->assertLedgerMatches();
    }

    public function test_the_current_user_loads_their_warehouses_once_however_many_there_are(): void
    {
        Warehouse::factory()->count(5)->create();

        DB::enableQueryLog();
        $this->actingAs($this->staff)->fromSpa()->getJson('/api/user')->assertOk();
        $assignmentQueries = collect(DB::getQueryLog())->filter(fn ($query) => str_contains($query['query'], 'user_warehouse'));

        // Not one query per warehouse per list: User::worksAt() reads the loaded list
        $this->assertCount(1, $assignmentQueries);
    }

    public function test_a_new_assignment_counts_straight_away_after_loading_the_current_user(): void
    {
        $elsewhere = StockLevel::factory()->create(['product_id' => $this->level->product_id, 'quantity' => 0]);

        // /api/user loads the staff member's warehouses to answer for every warehouse...
        $this->actingAs($this->staff)->fromSpa()->getJson('/api/user')->assertOk();
        $this->assertFalse($this->staff->relationLoaded('warehouses'));

        // ...but doesn't keep that list, so a warehouse assigned afterwards is allowed
        $this->staff->warehouses()->attach($elsewhere->warehouse_id);

        $this->actingAs($this->staff)->postJson('/api/stock-adjustments', [
            'product_id' => $elsewhere->product_id,
            'warehouse_id' => $elsewhere->warehouse_id,
            'mode' => 'change',
            'quantity' => 2,
            'reason' => 'Found',
        ])->assertOk();
    }

    public function test_the_current_user_lists_the_warehouses_they_may_send_stock_from(): void
    {
        $elsewhere = Warehouse::factory()->create();
        $unassigned = User::factory()->create();

        $this->actingAs($this->staff)->fromSpa()->getJson('/api/user')
            ->assertJsonPath('data.can.transfer_stock', true)
            ->assertJsonPath('data.can.transfer_stock_from_warehouse_ids', [$this->level->warehouse_id]);

        // No warehouse, no New transfer button
        $this->actingAs($unassigned)->fromSpa()->getJson('/api/user')
            ->assertJsonPath('data.can.transfer_stock', false)
            ->assertJsonPath('data.can.transfer_stock_from_warehouse_ids', []);

        $this->actingAs(User::factory()->manager()->create())->fromSpa()->getJson('/api/user')
            ->assertJsonPath('data.can.transfer_stock_from_warehouse_ids', [$this->level->warehouse_id, $elsewhere->id]);
    }

    public function test_a_transfer_is_validated(): void
    {
        $this->actingAs($this->staff)->postJson('/api/stock-transfers', [
            'from_warehouse_id' => $this->level->warehouse_id,
            'to_warehouse_id' => $this->level->warehouse_id,
            'items' => [
                ['product_id' => $this->level->product_id, 'quantity' => 1],
                ['product_id' => $this->level->product_id, 'quantity' => 0],
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['to_warehouse_id', 'items.0.product_id', 'items.1.quantity']);
    }

    public function test_a_transfer_larger_than_the_stock_is_rejected(): void
    {
        $this->actingAs($this->staff)->postJson('/api/stock-transfers', [
            'from_warehouse_id' => $this->level->warehouse_id,
            'to_warehouse_id' => Warehouse::factory()->create()->id,
            'items' => [['product_id' => $this->level->product_id, 'quantity' => 21]],
        ])->assertUnprocessable()->assertJsonValidationErrors('quantity');

        $this->assertSame(20, $this->level->fresh()->quantity);
    }

    public function test_only_managers_and_admins_change_reorder_settings(): void
    {
        $settings = ['reorder_point' => 25, 'reorder_qty' => 60];

        $this->actingAs($this->staff)->patchJson("/api/stock-levels/{$this->level->id}", $settings)->assertForbidden();

        $this->actingAs(User::factory()->manager()->create())
            ->patchJson("/api/stock-levels/{$this->level->id}", [...$settings, 'quantity' => 999])
            ->assertOk()
            ->assertJsonPath('data.reorder_point', 25)
            ->assertJsonPath('data.status', 'low')
            ->assertJsonPath('data.quantity', 20); // quantity is ignored: it only changes through the ledger
    }

    public function test_stock_levels_can_be_filtered_by_status(): void
    {
        StockLevel::factory()->create(['quantity' => 0, 'reorder_point' => 5]);   // out
        StockLevel::factory()->create(['quantity' => 2, 'reorder_point' => 9]);   // critical
        StockLevel::factory()->create(['quantity' => 50, 'reorder_point' => 5]);  // ok

        $get = fn (string $query) => $this->actingAs($this->staff)->getJson("/api/stock-levels?{$query}")->assertOk();

        $get('status=out')->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'out');
        $get('status=critical')->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'critical');
        $get('status=attention')->assertJsonCount(2, 'data');
        // the default sort puts the most urgent row first
        $get('')->assertJsonCount(4, 'data')->assertJsonPath('data.0.status', 'out');
    }

    public function test_deleted_products_disappear_from_the_inventory_list(): void
    {
        $this->adjust(['mode' => 'count', 'quantity' => 0, 'reason' => 'Clearance'])->assertOk();
        Product::find($this->level->product_id)->delete();

        $this->actingAs($this->staff)->getJson('/api/stock-levels')->assertJsonCount(0, 'data');
    }

    public function test_inactive_products_stay_in_the_inventory_list_marked_as_inactive(): void
    {
        Product::find($this->level->product_id)->update(['is_active' => false]);

        // Still listed (it may still have stock to sell off or move), but flagged
        $this->actingAs($this->staff)->getJson('/api/stock-levels')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.product.is_active', false);
    }
}
