<?php

namespace App\Http\Controllers;

use App\Enums\OrderStatus;
use App\Enums\SalesChannel;
use App\Http\Requests\OrderRequest;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Services\OrderService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** The Sales orders pages. The rules (and the stock) live in OrderService. */
class OrderController extends Controller
{
    public function __construct(private readonly OrderService $orders) {}

    /** GET /api/orders?search=&status=&warehouse_id=&channel=&page= */
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(OrderStatus::class)],
            'warehouse_id' => ['nullable', 'integer'],
            'channel' => ['nullable', Rule::enum(SalesChannel::class)],
        ]);

        $orders = Order::query()
            ->with(['customer:id,name,email,city', 'warehouse:id,code'])
            ->withSum('items as units', 'quantity')
            ->when($filters['search'] ?? null, fn ($q, $term) => $q->where(fn ($q) => $q
                ->where('order_number', 'like', "%{$term}%")
                ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$term}%"))))
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($filters['warehouse_id'] ?? null, fn ($q, $id) => $q->where('warehouse_id', $id))
            ->when($filters['channel'] ?? null, fn ($q, $channel) => $q->where('channel', $channel))
            // Uses the (status, placed_at) index when filtering by status
            ->latest('placed_at')
            ->latest('id')
            ->paginate(25)
            ->withQueryString();

        return OrderResource::collection($orders);
    }

    public function show(Order $order): OrderResource
    {
        return new OrderResource($order->load([
            'customer:id,name,email,city',
            'warehouse:id,code',
            'user:id,name',
            'items.product' => fn ($q) => $q->withTrashed()->select('id', 'sku', 'name'),
            // The ledger rows this order caused: the sale, and any return
            'stockMovements' => fn ($q) => $q->with(['user:id,name', 'warehouse:id,code', 'product' => fn ($p) => $p->withTrashed()])->latest('id'),
        ]));
    }

    public function store(OrderRequest $request): OrderResource
    {
        Gate::authorize('create', Order::class);

        return $this->show($this->orders->place($request->validated(), $request->user()));
    }

    /** POST /api/orders/{id}/pay: pending -> paid */
    public function pay(Order $order): OrderResource
    {
        Gate::authorize('create', Order::class);

        return $this->show($this->orders->markPaid($order));
    }

    /** POST /api/orders/{id}/fulfil: paid -> fulfilled */
    public function fulfil(Order $order): OrderResource
    {
        Gate::authorize('fulfil', $order);

        return $this->show($this->orders->fulfil($order));
    }

    /** POST /api/orders/{id}/cancel: before shipping, stock goes back */
    public function cancel(Request $request, Order $order): OrderResource
    {
        Gate::authorize('cancel', $order);

        return $this->show($this->orders->cancel($order, $request->user()));
    }

    /** POST /api/orders/{id}/refund  { restock: bool } */
    public function refund(Request $request, Order $order): OrderResource
    {
        Gate::authorize('cancel', $order);

        $data = $request->validate(['restock' => ['required', 'boolean']]);

        return $this->show($this->orders->refund($order, $request->user(), $data['restock']));
    }
}
