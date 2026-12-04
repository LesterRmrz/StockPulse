<?php

use App\Http\Controllers\AnalyticsController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProductMovementController;
use App\Http\Controllers\PurchaseOrderController;
use App\Http\Controllers\ReorderSuggestionController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SimulatorController;
use App\Http\Controllers\StockAdjustmentController;
use App\Http\Controllers\StockLevelController;
use App\Http\Controllers\StockTransferController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\WarehouseController;
use Illuminate\Support\Facades\Route;

/*
 * Everything here is served under /api (e.g. POST /api/login).
 * "throttle:login" uses the rate limiter defined in AppServiceProvider.
 * List them all with: php artisan route:list --path=api
 */

Route::middleware('throttle:login')->group(function () {
    Route::post('/login', [AuthController::class, 'login']);
    Route::post('/demo-login', [AuthController::class, 'demoLogin']);
});

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/user', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);

    // Catalog. apiResource = index, store, show, update, destroy in one line.
    // Who may write is decided by the policies in app/Policies.
    Route::apiResource('products', ProductController::class);
    Route::get('/products/{product}/movements', ProductMovementController::class);
    // withTrashed(): {product} normally can't find a soft-deleted product (404); here it must
    Route::post('/products/{product}/restore', [ProductController::class, 'restore'])->withTrashed();
    Route::apiResource('categories', CategoryController::class)->except('show');
    Route::apiResource('suppliers', SupplierController::class)->except('show');
    Route::apiResource('warehouses', WarehouseController::class)->only(['index', 'store', 'update']);

    // Inventory. Quantities only change through InventoryService.
    Route::get('/stock-levels', [StockLevelController::class, 'index']);
    Route::patch('/stock-levels/{stockLevel}', [StockLevelController::class, 'update']);
    Route::post('/stock-adjustments', StockAdjustmentController::class);
    Route::apiResource('stock-transfers', StockTransferController::class)->only(['index', 'show', 'store']);

    // Purchasing. Each lifecycle step is its own POST, so each can have its own
    // permission and its own rule in PurchaseOrderService.
    Route::get('/reorder-suggestions', ReorderSuggestionController::class);
    Route::apiResource('purchase-orders', PurchaseOrderController::class)->except('destroy');
    Route::post('/purchase-orders/{purchaseOrder}/submit', [PurchaseOrderController::class, 'submit']);
    Route::post('/purchase-orders/{purchaseOrder}/receive', [PurchaseOrderController::class, 'receive']);
    Route::post('/purchase-orders/{purchaseOrder}/cancel', [PurchaseOrderController::class, 'cancel']);

    // Sales. No update or delete: an order changes only through these steps.
    Route::get('/customers', CustomerController::class);
    Route::apiResource('orders', OrderController::class)->only(['index', 'show', 'store']);
    Route::post('/orders/{order}/pay', [OrderController::class, 'pay']);
    Route::post('/orders/{order}/fulfil', [OrderController::class, 'fulfil']);
    Route::post('/orders/{order}/cancel', [OrderController::class, 'cancel']);
    Route::post('/orders/{order}/refund', [OrderController::class, 'refund']);

    // Analytics (M5). Filters on all of them: ?days=7|30|90&warehouse_id=
    Route::get('/dashboard', DashboardController::class);
    Route::get('/analytics', AnalyticsController::class);
    Route::get('/reports/sales.csv', [ReportController::class, 'sales']);
    Route::get('/reports/products.csv', [ReportController::class, 'products']);

    // The order simulator (M4): see its status, start/stop it, change its speed
    Route::get('/simulator', [SimulatorController::class, 'show']);
    Route::put('/simulator', [SimulatorController::class, 'update']);
});
