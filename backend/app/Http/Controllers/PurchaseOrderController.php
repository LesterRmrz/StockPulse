<?php

namespace App\Http\Controllers;

use App\Enums\PurchaseOrderStatus;
use App\Http\Requests\PurchaseOrderRequest;
use App\Http\Resources\PurchaseOrderResource;
use App\Models\PurchaseOrder;
use App\Services\PurchaseOrderService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * The Purchase orders pages. The lifecycle rules live in PurchaseOrderService;
 * this class only checks permission, validates and returns JSON.
 */
class PurchaseOrderController extends Controller
{
    public function __construct(private readonly PurchaseOrderService $purchasing) {}

    /** GET /api/purchase-orders?search=&status=open|draft|...&warehouse_id=&supplier_id=&page= */
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in([...array_column(PurchaseOrderStatus::cases(), 'value'), 'open'])],
            'warehouse_id' => ['nullable', 'integer'],
            'supplier_id' => ['nullable', 'integer'],
        ]);
        $status = $filters['status'] ?? null;

        $orders = PurchaseOrder::query()
            ->with(['supplier:id,name,lead_time_days', 'warehouse:id,code,name'])
            ->withSum('items as units_ordered', 'quantity_ordered')
            ->withSum('items as units_received', 'quantity_received')
            ->when($filters['search'] ?? null, fn ($q, $term) => $q->where(fn ($q) => $q
                ->where('po_number', 'like', "%{$term}%")
                ->orWhereHas('supplier', fn ($s) => $s->where('name', 'like', "%{$term}%"))))
            ->when($status === 'open', fn ($q) => $q->whereIn('status', PurchaseOrderStatus::openValues()))
            ->when($status && $status !== 'open', fn ($q) => $q->where('status', $status))
            ->when($filters['warehouse_id'] ?? null, fn ($q, $id) => $q->where('warehouse_id', $id))
            ->when($filters['supplier_id'] ?? null, fn ($q, $id) => $q->where('supplier_id', $id))
            ->latest('id')
            ->paginate(25)
            ->withQueryString();

        return PurchaseOrderResource::collection($orders);
    }

    public function show(PurchaseOrder $purchaseOrder): PurchaseOrderResource
    {
        return new PurchaseOrderResource($purchaseOrder->load([
            'supplier:id,name,lead_time_days',
            'warehouse:id,code,name',
            'creator:id,name',
            // withTrashed: a product deleted later still shows on old purchase orders
            'items.product' => fn ($q) => $q->withTrashed()->select('id', 'sku', 'name'),
            // The ledger rows this PO caused: one "receipt" per product per delivery
            'stockMovements' => fn ($q) => $q->with(['user:id,name', 'warehouse:id,code', 'product' => fn ($p) => $p->withTrashed()])->latest('id'),
        ]));
    }

    public function store(PurchaseOrderRequest $request): PurchaseOrderResource
    {
        Gate::authorize('create', PurchaseOrder::class);

        $po = $this->purchasing->create($request->validated(), $request->user());

        return $this->show($po);
    }

    /** PUT /api/purchase-orders/{id}: drafts only (the service refuses anything else). */
    public function update(PurchaseOrderRequest $request, PurchaseOrder $purchaseOrder): PurchaseOrderResource
    {
        Gate::authorize('update', $purchaseOrder);

        return $this->show($this->purchasing->update($purchaseOrder, $request->validated()));
    }

    /** POST /api/purchase-orders/{id}/submit: draft -> ordered */
    public function submit(PurchaseOrder $purchaseOrder): PurchaseOrderResource
    {
        Gate::authorize('update', $purchaseOrder);

        return $this->show($this->purchasing->submit($purchaseOrder));
    }

    /** POST /api/purchase-orders/{id}/receive  { items: [{ id, quantity }] } */
    public function receive(Request $request, PurchaseOrder $purchaseOrder): PurchaseOrderResource
    {
        Gate::authorize('receive', $purchaseOrder);

        $data = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:0', 'max:100000'],
        ]);

        $quantities = collect($data['items'])->mapWithKeys(fn ($item) => [$item['id'] => $item['quantity']])->all();

        return $this->show($this->purchasing->receive($purchaseOrder, $quantities, $request->user()));
    }

    /** POST /api/purchase-orders/{id}/cancel */
    public function cancel(PurchaseOrder $purchaseOrder): PurchaseOrderResource
    {
        Gate::authorize('update', $purchaseOrder);

        return $this->show($this->purchasing->cancel($purchaseOrder));
    }
}
