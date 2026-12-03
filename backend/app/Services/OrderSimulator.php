<?php

namespace App\Services;

use App\Enums\MovementType;
use App\Enums\OrderStatus;
use App\Enums\Role;
use App\Enums\SalesChannel;
use App\Enums\SimulatorSpeed;
use App\Events\SimulatorUpdated;
use App\Exceptions\InsufficientStockException;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\StockLevel;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\Demand;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Pretend customers. Once per second (routes/console.php) a SimulatorTick job
 * calls tick(), which places a few orders and moves older ones along, all
 * through the same OrderService a person uses (docs/PLAN.md, rule 3).
 *
 * The on/off switch lives in the cache, not the database: it's a setting, not
 * business data. Clearing the cache simply turns the simulator off.
 *
 *   tick()
 *    ├── place orders:  pick products (popular ones more often), find a
 *    │                  warehouse that has them, OrderService::place()
 *    │                  nothing in stock anywhere -> a "lost sale"
 *    └── move older ones: paid for a minute -> fulfil (shipped),
 *                         pending for two minutes -> paid, or cancelled
 */
class OrderSimulator
{
    private const STATE = 'simulator.state';

    private const LOST_SALES = 'simulator.lost_sales';

    public const USER_EMAIL = 'simulator@stockpulse.test';

    public function __construct(private readonly OrderService $orders) {}

    /** What the Simulator page shows. */
    public function status(): array
    {
        $state = $this->state();
        $startedAt = $state['started_at'] ? Carbon::parse($state['started_at']) : null;

        return [
            'running' => $this->isRunning(),
            'speed' => $state['speed'],
            'orders_per_minute' => SimulatorSpeed::from($state['speed'])->ordersPerMinute(),
            'started_at' => $startedAt?->toJSON(),
            'stops_at' => $state['stops_at'],
            // Since the last start
            'orders_placed' => $startedAt
                ? Order::query()->where('user_id', $this->user()->id)->where('placed_at', '>=', $startedAt)->count()
                : 0,
            'lost_sales' => (int) Cache::get(self::LOST_SALES, 0),
        ];
    }

    /** Turns it on (or changes speed). It switches itself off after max_minutes. */
    public function start(SimulatorSpeed $speed): array
    {
        Cache::forever(self::STATE, [
            'on' => true,
            'speed' => $speed->value,
            'started_at' => now()->toJSON(),
            'stops_at' => now()->addMinutes(config('stockpulse.simulator.max_minutes'))->toJSON(),
        ]);
        Cache::forever(self::LOST_SALES, 0);

        return $this->announce();
    }

    public function stop(): array
    {
        Cache::forever(self::STATE, ['on' => false] + $this->state());

        return $this->announce();
    }

    /** Switched on and not past its stop time. */
    public function isRunning(): bool
    {
        $state = $this->state();

        return $state['on'] && $state['stops_at'] !== null && now()->lt($state['stops_at']);
    }

    /**
     * Whether the scheduler should queue a tick. True while on, including the
     * moment it runs out of time, so the tick can switch it off and tell everyone.
     */
    public function isSwitchedOn(): bool
    {
        return $this->state()['on'];
    }

    /** One second of activity. */
    public function tick(): void
    {
        if (! $this->isSwitchedOn()) {
            return;
        }
        if (! $this->isRunning()) {
            $this->stop(); // time's up

            return;
        }

        // e.g. 20 orders a minute = 0.33 a second: one order a third of the time
        $perSecond = SimulatorSpeed::from($this->state()['speed'])->ordersPerMinute() / 60;
        $count = (int) floor($perSecond) + (mt_rand() / mt_getrandmax() < fmod($perSecond, 1) ? 1 : 0);

        for ($i = 0; $i < $count; $i++) {
            $this->placeOne();
        }

        $this->moveOrdersAlong();
    }

    /**
     * One customer order. Returns null when nothing they wanted was in stock
     * (a lost sale), or when another order took the last units first.
     */
    public function placeOne(): ?Order
    {
        $wanted = $this->pickBasket();
        $customerId = Customer::query()->inRandomOrder()->value('id');
        if (! $wanted || $customerId === null) {
            return null;
        }

        [$warehouseId, $lines] = $this->pickWarehouse($wanted);
        if ($warehouseId === null) {
            $this->lostSale(); // out of stock everywhere

            return null;
        }

        $channel = Demand::pick(Demand::CHANNELS);

        try {
            $order = $this->orders->place([
                'customer_id' => $customerId,
                'warehouse_id' => $warehouseId,
                'channel' => $channel,
                // A few customers pay by bank transfer later
                'paid' => mt_rand(1, 100) > config('stockpulse.simulator.pending_percent'),
                'items' => collect($lines)->map(fn ($quantity, $productId) => ['product_id' => $productId, 'quantity' => $quantity])->values()->all(),
            ], $this->user());
        } catch (InsufficientStockException) {
            // Between our check and the row lock, another order (the second queue
            // worker, or a person) took the stock. The lock did its job.
            $this->lostSale();

            return null;
        }

        // In-store sales leave with the customer
        if ($channel === SalesChannel::Pos->value && $order->status === OrderStatus::Paid) {
            $order = $this->orders->fulfil($order);
        }

        return $order;
    }

    /**
     * The warehouse team's side: ship paid orders after a minute, and settle
     * pending ones after two (most pay, some never do and are cancelled).
     * Only the simulator's own orders, never one a person placed.
     */
    public function moveOrdersAlong(): void
    {
        $config = config('stockpulse.simulator');
        $mine = fn () => Order::query()->where('user_id', $this->user()->id)->oldest('placed_at')->limit(3);

        $toShip = $mine()->where('status', OrderStatus::Paid)
            ->where('placed_at', '<=', now()->subSeconds($config['ship_after_seconds']))->get();
        foreach ($toShip as $order) {
            $this->attempt(fn () => $this->orders->fulfil($order));
        }

        $unpaid = $mine()->where('status', OrderStatus::Pending)
            ->where('placed_at', '<=', now()->subSeconds($config['pay_within_seconds']))->get();
        foreach ($unpaid as $order) {
            $this->attempt(fn () => mt_rand(1, 100) <= 75
                ? $this->orders->markPaid($order)
                : $this->orders->cancel($order, $this->user()));
        }
    }

    /** The user the simulator acts as. Shows as "Order simulator" in the ledger. */
    public function user(): User
    {
        return User::query()->firstOrCreate(
            ['email' => self::USER_EMAIL],
            // Nobody knows this password, so nobody can sign in as the simulator
            ['name' => 'Order simulator', 'role' => Role::Staff, 'is_demo' => false, 'password' => Str::random(40)],
        );
    }

    /**
     * 1 to 4 different products, popular ones more often.
     *
     * @return array<int, int> product_id => quantity
     */
    private function pickBasket(): array
    {
        $popularity = $this->popularity();
        if (! $popularity) {
            return [];
        }

        $basket = [];
        $lines = Demand::pick(Demand::LINES_PER_ORDER);
        for ($i = 0; $i < $lines; $i++) {
            $basket[Demand::pick($popularity)] = Demand::pick(Demand::UNITS_PER_LINE);
        }

        return $basket; // picking the same product twice keeps one line
    }

    /**
     * The active warehouse that can fill the most lines (ties: random). Lines it
     * can't fill are dropped: the customer buys what's there.
     *
     * @param  array<int, int>  $wanted  product_id => quantity
     * @return array{0: ?int, 1: array<int, int>}
     */
    private function pickWarehouse(array $wanted): array
    {
        $levels = StockLevel::query()
            ->whereIn('product_id', array_keys($wanted))
            ->whereHas('warehouse', fn ($q) => $q->where('is_active', true))
            ->whereHas('product', fn ($q) => $q->where('is_active', true))
            ->get(['product_id', 'warehouse_id', 'quantity']);

        $fillable = $levels
            ->filter(fn (StockLevel $level) => $level->quantity >= $wanted[$level->product_id])
            ->groupBy('warehouse_id')
            ->map(fn ($rows) => $rows->mapWithKeys(fn (StockLevel $level) => [$level->product_id => $wanted[$level->product_id]])->all());

        if ($fillable->isEmpty()) {
            return [null, []];
        }

        $most = $fillable->max(fn ($lines) => count($lines));
        $warehouseId = $fillable->filter(fn ($lines) => count($lines) === $most)->keys()->random();

        return [$warehouseId, $fillable[$warehouseId]];
    }

    /**
     * product_id => weight: units sold in the last 30 days, plus 1 so new
     * products still sell sometimes. Cached for 10 minutes (one query instead of
     * one per order).
     *
     * @return array<int, int>
     */
    private function popularity(): array
    {
        return Cache::remember('simulator.popularity', 600, function () {
            $sold = StockMovement::query()
                ->where('type', MovementType::Sale)
                ->where('created_at', '>=', now()->subDays(30))
                ->groupBy('product_id')
                ->selectRaw('product_id, -SUM(quantity_change) AS units')
                ->pluck('units', 'product_id');

            return Product::query()->where('is_active', true)->pluck('id')
                ->mapWithKeys(fn (int $id) => [$id => (int) ($sold[$id] ?? 0) + 1])
                ->all();
        });
    }

    /** Runs one order step; skips it if another worker already moved that order. */
    private function attempt(callable $step): void
    {
        try {
            $step();
        } catch (ValidationException) {
            // lockAndCheck saw a different status: someone got there first
        }
    }

    private function lostSale(): void
    {
        Cache::increment(self::LOST_SALES);
    }

    /** @return array{on: bool, speed: string, started_at: ?string, stops_at: ?string} */
    private function state(): array
    {
        return Cache::get(self::STATE) ?? [
            'on' => false,
            'speed' => SimulatorSpeed::Normal->value,
            'started_at' => null,
            'stops_at' => null,
        ];
    }

    /** Sends the new status to every open Simulator page, and returns it. */
    private function announce(): array
    {
        $status = $this->status();
        SimulatorUpdated::dispatch($status);

        return $status;
    }
}
