<?php

namespace Tests\Feature;

use App\Enums\MovementType;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\StockLevel;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\DailyStatsRollup;
use App\Services\InventoryService;
use App\Services\OrderService;
use App\Support\ReportPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The daily rollup, the dashboard and analytics numbers, and the CSV exports.
 *
 * Every test uses the same small, hand-made week (shop timezone Asia/Manila):
 *
 *   Mar 1   +50 lamps, +50 cables on the shelf
 *   Mar 8   A  10:00  2 lamps + 1 cable  web          45.00
 *           B  23:30  1 lamp             marketplace  20.00
 *   Mar 9   C  00:30  3 lamps            web          60.00   (still Mar 8 in UTC!)
 *           D  09:00  4 lamps            cancelled    not a sale, stock comes back
 *           E  10:00  1 cable            refunded     not a sale, damaged: no restock
 *   "now" = Mar 10, 12:00
 *
 * Lamp: sells 20.00, costs 12.00. Cable: sells 5.00, costs 2.00.
 */
class AnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private const TZ = 'Asia/Manila';

    private User $manager;

    private Warehouse $warehouse;

    private Product $lamp;

    private Product $cable;

    private Customer $customer;

    /** @var array<string, Order> */
    private array $orders = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['stockpulse.timezone' => self::TZ]);
        $this->manager = User::factory()->manager()->create();
        $this->warehouse = Warehouse::factory()->create();
        $this->customer = Customer::factory()->create();
        $this->lamp = Product::factory()->create(['category_id' => Category::factory()->create(['name' => 'Lighting'])->id, 'sell_price' => '20.00', 'cost_price' => '12.00']);
        $this->cable = Product::factory()->create(['category_id' => Category::factory()->create(['name' => 'Cables'])->id, 'sell_price' => '5.00', 'cost_price' => '2.00']);

        StockLevel::factory()->create(['product_id' => $this->lamp->id, 'warehouse_id' => $this->warehouse->id, 'quantity' => 0, 'reorder_point' => 10]);
        // The cable's reorder point is above its stock, so it counts as "low"
        StockLevel::factory()->create(['product_id' => $this->cable->id, 'warehouse_id' => $this->warehouse->id, 'quantity' => 0, 'reorder_point' => 60]);

        $this->at('2026-03-01 09:00');
        foreach ([$this->lamp, $this->cable] as $product) {
            app(InventoryService::class)->record($product->id, $this->warehouse->id, 50, MovementType::Adjustment, null, 'Opening stock');
        }

        $orders = app(OrderService::class);
        $this->at('2026-03-08 10:00');
        $this->orders['A'] = $this->place([[$this->lamp, 2], [$this->cable, 1]], 'web');
        $this->at('2026-03-08 23:30');
        $this->orders['B'] = $this->place([[$this->lamp, 1]], 'marketplace');
        $this->at('2026-03-09 00:30');
        $this->orders['C'] = $this->place([[$this->lamp, 3]], 'web');
        $this->at('2026-03-09 09:00');
        $orders->cancel($this->place([[$this->lamp, 4]], 'web'), $this->manager);
        $this->at('2026-03-09 10:00');
        $refunded = $orders->fulfil($this->place([[$this->cable, 1]], 'web'));
        $orders->refund($refunded, $this->manager, restock: false);

        $this->at('2026-03-10 12:00');
    }

    private function at(string $manilaTime): void
    {
        $this->travelTo(CarbonImmutable::parse($manilaTime, self::TZ));
    }

    private function place(array $lines, string $channel): Order
    {
        return app(OrderService::class)->place([
            'customer_id' => $this->customer->id,
            'warehouse_id' => $this->warehouse->id,
            'channel' => $channel,
            'items' => array_map(fn ($line) => ['product_id' => $line[0]->id, 'quantity' => $line[1]], $lines),
        ], $this->manager);
    }

    private function rollup(int $days = 10): void
    {
        app(DailyStatsRollup::class)->rollup(ReportPeriod::lastDays($days));
    }

    private function stat(string $date, Product $product): object
    {
        return DB::table('daily_product_stats')->where(['date' => $date, 'product_id' => $product->id])->sole();
    }

    public function test_the_rollup_counts_sales_by_the_shops_own_day(): void
    {
        $this->rollup();

        $lampMar8 = $this->stat('2026-03-08', $this->lamp);
        $this->assertSame([3, '60.00', '36.00'], [$lampMar8->units_sold, $lampMar8->revenue, $lampMar8->cogs]);

        // Order C was placed at 16:30 UTC on Mar 8, which is 00:30 on Mar 9 in Manila
        $this->assertSame('2026-03-08', $this->orders['C']->placed_at->utc()->toDateString());
        $this->assertSame(3, $this->stat('2026-03-09', $this->lamp)->units_sold);

        // The cancelled order (D) and the refunded one (E) are not sales
        $this->assertSame(0, $this->stat('2026-03-09', $this->cable)->units_sold);
        $this->assertSame(1, $this->stat('2026-03-08', $this->cable)->units_sold);
    }

    public function test_the_rollup_records_the_stock_left_at_the_end_of_each_day(): void
    {
        $this->rollup();

        $this->assertSame(50, $this->stat('2026-03-07', $this->lamp)->closing_qty);
        $this->assertSame(47, $this->stat('2026-03-08', $this->lamp)->closing_qty); // A, B
        $this->assertSame(44, $this->stat('2026-03-09', $this->lamp)->closing_qty); // C; D taken and given back
        $this->assertSame(48, $this->stat('2026-03-09', $this->cable)->closing_qty); // A; E's cable not restocked
        $this->assertSame('528.00', $this->stat('2026-03-09', $this->lamp)->closing_value); // 44 x 12.00

        // The last day always matches the stock right now
        $this->assertSame(44, StockLevel::where('product_id', $this->lamp->id)->value('quantity'));
        $this->assertSame(44, $this->stat('2026-03-10', $this->lamp)->closing_qty);
    }

    public function test_running_the_rollup_again_replaces_instead_of_adding(): void
    {
        $this->rollup();
        $this->rollup();

        $this->assertSame(20, DB::table('daily_product_stats')->count()); // 10 days x 2 stock rows
        $this->assertSame(3, $this->stat('2026-03-08', $this->lamp)->units_sold);
    }

    public function test_a_refund_after_the_night_is_picked_up_by_the_next_rollup(): void
    {
        $this->rollup();
        $this->assertSame(3, $this->stat('2026-03-08', $this->lamp)->units_sold);

        app(OrderService::class)->refund(app(OrderService::class)->fulfil($this->orders['B']), $this->manager);
        Artisan::call('stats:rollup'); // what the nightly job runs: the last 35 days

        $this->assertSame(2, $this->stat('2026-03-08', $this->lamp)->units_sold); // B no longer counts
    }

    public function test_the_dashboard_adds_up_the_week(): void
    {
        $this->rollup();

        $data = $this->actingAs($this->manager)->getJson('/api/dashboard?days=7')->assertOk()->json('data');

        $this->assertSame(['from' => '2026-03-04', 'to' => '2026-03-10', 'days' => 7, 'timezone' => self::TZ, 'warehouse_id' => null], $data['period']);

        // A + B + C = 45 + 20 + 60. Cost: 6 lamps x 12 + 1 cable x 2 = 74
        $kpis = $data['kpis'];
        $this->assertSame('125.00', $kpis['sales']['value']);
        $this->assertSame('0.00', $kpis['sales']['previous']);
        $this->assertSame('51.00', $kpis['gross_profit']['value']);
        $this->assertEquals(40.8, $kpis['margin']['value']);
        $this->assertSame(3, $kpis['orders']['value']);
        $this->assertSame('41.66', $kpis['average_order']['value']); // 125 / 3, rounded down to the cent
        $this->assertSame('624.00', $kpis['stock_value']['value']); // 44 x 12 + 48 x 2
        $this->assertSame(['low' => 1, 'critical' => 0, 'out' => 0], $kpis['needs_attention']);

        // One point per day, empty days included
        $this->assertCount(7, $data['trend']);
        $this->assertSame(['date' => '2026-03-08', 'sales' => '65.00', 'profit' => '27.00', 'units' => 4], $data['trend'][4]);
        $this->assertSame('0.00', $data['trend'][0]['sales']);

        $this->assertSame($this->lamp->id, $data['top_products'][0]['id']);
        $this->assertSame('120.00', $data['top_products'][0]['sales']);

        // 44 lamps at 6 sold in 30 days (0.2 a day) = 220 days
        $this->assertSame($this->lamp->id, $data['running_out'][0]['product']['id']);
        $this->assertSame(220, $data['running_out'][0]['days_left']);
    }

    public function test_analytics_splits_sales_by_channel_category_and_product(): void
    {
        $this->rollup();

        $data = $this->actingAs($this->manager)->getJson('/api/analytics?days=7')->assertOk()->json('data');

        $this->assertSame([
            ['channel' => 'web', 'orders' => 2, 'sales' => '105.00'],
            ['channel' => 'marketplace', 'orders' => 1, 'sales' => '20.00'],
        ], $data['channels']);
        $this->assertSame(['Lighting', 'Cables'], array_column($data['categories'], 'name'));

        $lamp = collect($data['products'])->firstWhere('id', $this->lamp->id);
        $this->assertSame([6, '120.00', '48.00', 44, 220], [$lamp['units'], $lamp['sales'], $lamp['gross_profit'], $lamp['stock'], $lamp['days_left']]);
        $this->assertNotNull($lamp['turnover']);
    }

    public function test_the_warehouse_filter_narrows_every_number(): void
    {
        $this->rollup();
        $other = Warehouse::factory()->create();

        $this->actingAs($this->manager)->getJson("/api/dashboard?days=7&warehouse_id={$other->id}")
            ->assertOk()
            ->assertJsonPath('data.kpis.sales.value', '0.00')
            ->assertJsonPath('data.kpis.orders.value', 0)
            ->assertJsonPath('data.top_products', []);
    }

    public function test_todays_numbers_refresh_at_most_every_few_seconds(): void
    {
        $this->rollup();
        $sales = fn () => $this->actingAs($this->manager)->getJson('/api/dashboard?days=7')->json('data.kpis.sales.value');

        $this->place([[$this->lamp, 1]], 'pos');
        $this->assertSame('145.00', $sales()); // today was recomputed on the first visit

        $this->place([[$this->lamp, 1]], 'pos');
        $this->assertSame('145.00', $sales()); // within 5 seconds: the same numbers

        $this->travel(6)->seconds();
        $this->assertSame('165.00', $sales());
    }

    public function test_only_the_three_ranges_are_accepted(): void
    {
        $this->actingAs($this->manager)->getJson('/api/dashboard?days=14')->assertUnprocessable()->assertJsonValidationErrors('days');
        $this->actingAs($this->manager)->getJson('/api/analytics?warehouse_id=999999')->assertUnprocessable()->assertJsonValidationErrors('warehouse_id');
    }

    public function test_managers_export_csv_and_staff_cannot(): void
    {
        $this->rollup();

        $csv = $this->actingAs($this->manager)->get('/api/reports/sales.csv?days=7')
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8')
            ->streamedContent();

        $this->assertStringStartsWith("\u{FEFF}Date,SKU,Product,Warehouse", $csv);
        $this->assertStringContainsString("2026-03-08,{$this->lamp->sku},", $csv);
        $this->assertSame(4, substr_count($csv, "\n")); // header + lamp Mar 8, cable Mar 8, lamp Mar 9

        $this->actingAs(User::factory()->create())->get('/api/reports/sales.csv')->assertForbidden();
        $this->actingAs(User::factory()->create())->getJson('/api/user')->assertJsonPath('data.can.export_reports', false);
    }

    public function test_a_signed_out_download_gets_401_not_a_crash(): void
    {
        // get(), not getJson(): like an address typed into the browser, it doesn't ask for JSON.
        $this->get('/api/reports/sales.csv')
            ->assertUnauthorized()
            ->assertExactJson(['message' => 'Unauthenticated.']);
    }

    public function test_a_product_name_cannot_run_as_a_spreadsheet_formula(): void
    {
        $this->lamp->update(['name' => '=HYPERLINK("http://evil.test")']);

        $csv = $this->actingAs($this->manager)->get('/api/reports/products.csv?days=7')->assertOk()->streamedContent();

        $this->assertStringContainsString('"\'=HYPERLINK(""http://evil.test"")"', $csv);
    }

    public function test_the_rollup_runs_every_night(): void
    {
        Artisan::call('schedule:list');

        $this->assertStringContainsString('stats:rollup', Artisan::output());
    }
}
