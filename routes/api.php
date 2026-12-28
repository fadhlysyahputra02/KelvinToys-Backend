<?php

use App\Http\Controllers\Api\V1\Admin\AdminDashboardController;
use App\Http\Controllers\Api\V1\Admin\AdminReportController;
use App\Http\Controllers\Api\V1\Admin\AdminReturnController;
use App\Http\Controllers\Api\V1\Admin\CustomerController as AdminCustomerController;
use App\Http\Controllers\Api\V1\Admin\EmployeeController;
use App\Http\Controllers\Api\V1\Admin\InventoryController as AdminInventoryController;
use App\Http\Controllers\Api\V1\Admin\InvoiceController as AdminInvoiceController;
use App\Http\Controllers\Api\V1\Admin\OrderController as AdminOrderController;
use App\Http\Controllers\Api\V1\Admin\OrderFinalizeController;
use App\Http\Controllers\Api\V1\Admin\ProductController as AdminProductController;
use App\Http\Controllers\Api\V1\Admin\ProductCostController;
use App\Http\Controllers\Api\V1\Admin\ProductImportController;
use App\Http\Controllers\Api\V1\Admin\SalesController;
use App\Http\Controllers\Api\V1\Admin\StockOperationController;
use App\Http\Controllers\Api\V1\Admin\UnifiedProductController;
use App\Http\Controllers\Api\V1\Admin\StockLocationController;
use App\Http\Controllers\Api\V1\Admin\WarehouseUserController;
use App\Http\Controllers\Api\V1\AdminGudang\AdminGudangProductController;
use App\Http\Controllers\Api\V1\AppUpdateController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Api\V1\DraftHoldController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\InventoryController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\ProductBookingController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\RecoveryController;
use App\Http\Controllers\Api\V1\ReturnController;
use App\Http\Controllers\Api\V1\SaleController;
use App\Http\Controllers\Api\V1\Warehouse\WarehouseChecklistController;
use App\Http\Controllers\Api\V1\Warehouse\WarehouseProductController;
use App\Models\User;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::get('/health', HealthController::class);

    // Manifest update in-app Android: publik agar bisa dicek sebelum login.
    Route::middleware('throttle:app-update')
        ->get('/app-update', AppUpdateController::class);

    Route::prefix('auth')->group(function (): void {
        Route::middleware('throttle:auth-login')->group(function (): void {
            Route::post('/web/login', [AuthController::class, 'webLogin']);
            Route::post('/mobile/login', [AuthController::class, 'mobileLogin']);
        });

        Route::middleware(['auth:sanctum', 'auth.session_valid'])->group(function (): void {
            Route::get('/me', [AuthController::class, 'me']);
            Route::post('/logout', [AuthController::class, 'logout']);

            Route::middleware([
                'role:'.User::ROLE_ADMINISTRATOR,
                'throttle:auth-change-password',
            ])->post('/change-password', [AuthController::class, 'changePassword']);
        });
    });

    Route::prefix('products')
        ->middleware(['auth:sanctum', 'auth.session_valid', 'role:'.User::ROLE_ADMINISTRATOR.','.User::ROLE_SALES])
        ->group(function (): void {
            Route::get('/', [ProductController::class, 'index']);
            Route::get('/{id}', [ProductController::class, 'show'])->whereNumber('id');
            Route::get('/{id}/bookings', [ProductBookingController::class, 'show'])->whereNumber('id');
        });

    Route::prefix('admin/products')
        ->middleware(['auth:sanctum', 'auth.session_valid', 'role:'.User::ROLE_ADMINISTRATOR, 'throttle:admin-sensitive'])
        ->group(function (): void {
            Route::get('/similar-candidates', [AdminProductController::class, 'similarCandidates']);
            Route::get('/import/template', [ProductImportController::class, 'template']);
            Route::post('/import/preview', [ProductImportController::class, 'preview']);
            Route::post('/import', [ProductImportController::class, 'store']);
            Route::post('/unified', [UnifiedProductController::class, 'store']);
            Route::post('/', [AdminProductController::class, 'store']);
            Route::patch('/{id}', [AdminProductController::class, 'update'])->whereNumber('id');
            Route::patch('/{id}/status', [AdminProductController::class, 'updateStatus'])->whereNumber('id');
            Route::delete('/{id}', [AdminProductController::class, 'destroy'])->whereNumber('id');
            Route::patch('/{id}/cost', [ProductCostController::class, 'updateCost'])->whereNumber('id');
            Route::get('/{id}/cost-history', [ProductCostController::class, 'history'])->whereNumber('id');
        });

    Route::prefix('inventory')
        ->middleware(['auth:sanctum', 'auth.session_valid', 'role:'.User::ROLE_ADMINISTRATOR.','.User::ROLE_SALES])
        ->group(function (): void {
            Route::get('/products', [InventoryController::class, 'index']);
            Route::get('/products/{id}', [InventoryController::class, 'show'])->whereNumber('id');
        });

    Route::prefix('admin/inventory')
        ->middleware(['auth:sanctum', 'auth.session_valid', 'role:'.User::ROLE_ADMINISTRATOR, 'throttle:admin-sensitive'])
        ->group(function (): void {
            Route::post('/initial-stock', [AdminInventoryController::class, 'initialStock']);
            Route::post('/restock', [AdminInventoryController::class, 'restock']);
            Route::get('/receipts', [AdminInventoryController::class, 'receipts']);
            Route::get('/receipts/{id}', [AdminInventoryController::class, 'showReceipt'])->whereNumber('id');
            Route::get('/movements', [AdminInventoryController::class, 'movements']);

            Route::prefix('operations')->group(function (): void {
                Route::get('/', [StockOperationController::class, 'index']);
                Route::get('/{id}', [StockOperationController::class, 'show'])->whereNumber('id');
                Route::post('/mark-unsellable', [StockOperationController::class, 'markUnsellable']);
                Route::post('/receive-unsellable', [StockOperationController::class, 'receiveUnsellable']);
                Route::post('/restore-sellable', [StockOperationController::class, 'restoreSellable']);
                Route::post('/write-off-unsellable', [StockOperationController::class, 'writeOffUnsellable']);
                Route::post('/adjust', [StockOperationController::class, 'adjust']);
            });
        });

    Route::prefix('orders')
        ->middleware(['auth:sanctum', 'auth.session_valid', 'role:'.User::ROLE_ADMINISTRATOR.','.User::ROLE_SALES])
        ->group(function (): void {
            Route::get('/', [OrderController::class, 'index']);
            Route::post('/', [OrderController::class, 'store']);
            Route::get('/{id}', [OrderController::class, 'show'])->whereNumber('id');
            Route::patch('/{id}', [OrderController::class, 'update'])->whereNumber('id');
            Route::post('/{id}/confirm', [OrderController::class, 'confirm'])->whereNumber('id');
            Route::put('/{id}/hold-line', [DraftHoldController::class, 'setHoldLine'])->whereNumber('id');
            Route::post('/{id}/hold/heartbeat', [DraftHoldController::class, 'heartbeat'])->whereNumber('id');
            Route::post('/{id}/hold/release', [DraftHoldController::class, 'release'])->whereNumber('id');
            Route::post('/{id}/hold/reacquire', [DraftHoldController::class, 'reacquire'])->whereNumber('id');
        });

    Route::prefix('admin/orders')
        ->middleware(['auth:sanctum', 'auth.session_valid', 'role:'.User::ROLE_ADMINISTRATOR, 'throttle:admin-sensitive'])
        ->group(function (): void {
            Route::patch('/{id}', [AdminOrderController::class, 'revise'])->whereNumber('id');
            Route::post('/{id}/cancel', [AdminOrderController::class, 'cancel'])->whereNumber('id');
            Route::post('/{id}/finalize-preview', [OrderFinalizeController::class, 'preview'])->whereNumber('id');
            Route::post('/{id}/finalize', [OrderFinalizeController::class, 'finalize'])->whereNumber('id');
            Route::get('/{id}/invoice', [AdminInvoiceController::class, 'showByOrder'])->whereNumber('id');
        });

    Route::prefix('admin/sales')
        ->middleware(['auth:sanctum', 'auth.session_valid', 'role:'.User::ROLE_ADMINISTRATOR, 'throttle:admin-sensitive'])
        ->group(function (): void {
            Route::get('/{id}/invoice', [AdminInvoiceController::class, 'showBySale'])->whereNumber('id');
            Route::post('/{id}/invoice-events', [AdminInvoiceController::class, 'recordEvent'])->whereNumber('id');
            Route::get('/{id}/returnable', [AdminReturnController::class, 'returnableSale'])->whereNumber('id');
            Route::post('/{id}/returns/preview', [AdminReturnController::class, 'preview'])->whereNumber('id');
            Route::post('/{id}/returns', [AdminReturnController::class, 'store'])->whereNumber('id');
        });

    Route::prefix('admin/returns')
        ->middleware(['auth:sanctum', 'auth.session_valid', 'role:'.User::ROLE_ADMINISTRATOR, 'throttle:admin-sensitive'])
        ->group(function (): void {
            Route::get('/returnable-sales', [AdminReturnController::class, 'returnableSales']);
            Route::post('/{id}/refund', [AdminReturnController::class, 'refund'])->whereNumber('id');
            Route::post('/{id}/inspect', [AdminReturnController::class, 'inspect'])->whereNumber('id');
            Route::get('/{id}/receipt', [AdminReturnController::class, 'receipt'])->whereNumber('id');
        });

    Route::middleware(['auth:sanctum', 'auth.session_valid', 'role:'.User::ROLE_ADMINISTRATOR, 'throttle:admin-sensitive'])
        ->get('/admin/dashboard', AdminDashboardController::class);

    Route::prefix('admin/reports')
        ->middleware(['auth:sanctum', 'auth.session_valid', 'role:'.User::ROLE_ADMINISTRATOR, 'throttle:admin-sensitive'])
        ->group(function (): void {
            Route::get('/summary', [AdminReportController::class, 'summary']);
            Route::get('/trends', [AdminReportController::class, 'trends']);
            Route::get('/by-sales', [AdminReportController::class, 'bySales']);
            Route::get('/by-product', [AdminReportController::class, 'byProduct']);
            Route::get('/sales', [AdminReportController::class, 'sales']);
            Route::get('/returns', [AdminReportController::class, 'returns']);
        });

    Route::prefix('returns')
        ->middleware(['auth:sanctum', 'auth.session_valid', 'role:'.User::ROLE_ADMINISTRATOR.','.User::ROLE_SALES])
        ->group(function (): void {
            Route::get('/', [ReturnController::class, 'index']);
            Route::get('/{id}', [ReturnController::class, 'show'])->whereNumber('id');
        });

    Route::prefix('sales')
        ->middleware(['auth:sanctum', 'auth.session_valid', 'role:'.User::ROLE_ADMINISTRATOR.','.User::ROLE_SALES])
        ->group(function (): void {
            Route::get('/', [SaleController::class, 'index']);
            Route::get('/{id}', [SaleController::class, 'show'])->whereNumber('id');
        });

    Route::prefix('customers')
        ->middleware(['auth:sanctum', 'auth.session_valid', 'role:'.User::ROLE_ADMINISTRATOR.','.User::ROLE_SALES])
        ->group(function (): void {
            Route::get('/', [CustomerController::class, 'index']);
            Route::get('/{id}', [CustomerController::class, 'show'])->whereNumber('id');
        });

    Route::prefix('recovery')
        ->middleware(['auth:sanctum', 'auth.session_valid', 'role:'.User::ROLE_ADMINISTRATOR.','.User::ROLE_SALES, 'throttle:recovery-lookup'])
        ->group(function (): void {
            Route::get('/operations', [RecoveryController::class, 'showOperation']);
        });

    Route::prefix('admin/customers')
        ->middleware(['auth:sanctum', 'auth.session_valid', 'role:'.User::ROLE_ADMINISTRATOR, 'throttle:admin-sensitive'])
        ->group(function (): void {
            Route::get('/similar-candidates', [AdminCustomerController::class, 'similarCandidates']);
            Route::post('/', [AdminCustomerController::class, 'store']);
            Route::patch('/{id}', [AdminCustomerController::class, 'update'])->whereNumber('id');
            Route::patch('/{id}/status', [AdminCustomerController::class, 'updateStatus'])->whereNumber('id');
        });

    Route::prefix('admin/sales')
        ->middleware(['auth:sanctum', 'auth.session_valid', 'role:'.User::ROLE_ADMINISTRATOR, 'throttle:admin-sensitive'])
        ->group(function (): void {
            Route::get('/', [SalesController::class, 'index']);
            Route::post('/', [SalesController::class, 'store']);
            Route::patch('/{id}', [SalesController::class, 'update'])->whereNumber('id');
            Route::patch('/{id}/status', [SalesController::class, 'updateStatus'])->whereNumber('id');
            Route::post('/{id}/reset-password', [SalesController::class, 'resetPassword'])->whereNumber('id');
            Route::delete('/{id}', [SalesController::class, 'destroy'])->whereNumber('id');
        });

    Route::prefix('notifications')
        ->middleware(['auth:sanctum', 'auth.session_valid'])
        ->group(function (): void {
            Route::get('/', [NotificationController::class, 'index']);
            Route::get('/unread-count', [NotificationController::class, 'unreadCount']);
            Route::post('/read-all', [NotificationController::class, 'readAll']);
            Route::post('/{id}/read', [NotificationController::class, 'read'])->whereNumber('id');
        });

    // Gudang luar: admin utama mengelola lokasi stok store-nya
    // (lokasi bawaan store + gudang luar type=external).
    Route::prefix('admin/stock-locations')
        ->middleware(['auth:sanctum', 'auth.session_valid', 'role:'.User::ROLE_ADMINISTRATOR, 'throttle:admin-sensitive'])
        ->group(function (): void {
            Route::get('/', [StockLocationController::class, 'index']);
            Route::post('/', [StockLocationController::class, 'store']);
            Route::patch('/{id}', [StockLocationController::class, 'update'])->whereNumber('id');
            Route::delete('/{id}', [StockLocationController::class, 'destroy'])->whereNumber('id');
        });

    // Akun karyawan multi-akses (sales/warehouse/admin_gudang dalam
    // satu akun) dikelola admin utama toko yang sama. Endpoint akun
    // sales/gudang lama di bawah tetap jalan untuk akun satu akses.
    Route::prefix('admin/employees')
        ->middleware(['auth:sanctum', 'auth.session_valid', 'role:'.User::ROLE_ADMINISTRATOR, 'throttle:admin-sensitive'])
        ->group(function (): void {
            Route::get('/', [EmployeeController::class, 'index']);
            Route::post('/', [EmployeeController::class, 'store']);
            Route::patch('/{id}', [EmployeeController::class, 'update'])->whereNumber('id');
            Route::post('/{id}/reset-password', [EmployeeController::class, 'resetPassword'])->whereNumber('id');
            Route::delete('/{id}', [EmployeeController::class, 'destroy'])->whereNumber('id');
        });

    // Akun gudang dikelola admin toko yang sama (pola akun sales).
    Route::prefix('admin/warehouse-users')
        ->middleware(['auth:sanctum', 'auth.session_valid', 'role:'.User::ROLE_ADMINISTRATOR, 'throttle:admin-sensitive'])
        ->group(function (): void {
            Route::get('/', [WarehouseUserController::class, 'index']);
            Route::post('/', [WarehouseUserController::class, 'store']);
            Route::patch('/{id}', [WarehouseUserController::class, 'update'])->whereNumber('id');
            Route::patch('/{id}/status', [WarehouseUserController::class, 'updateStatus'])->whereNumber('id');
            Route::post('/{id}/reset-password', [WarehouseUserController::class, 'resetPassword'])->whereNumber('id');
            Route::delete('/{id}', [WarehouseUserController::class, 'destroy'])->whereNumber('id');
        });

    // Stok gudang luar untuk admin_gudang: tambah/hapus/edit qty di
    // gudang luar tempat ia terikat saja (tanpa harga/modal).
    Route::prefix('admin-gudang/products')
        ->middleware(['auth:sanctum', 'auth.session_valid', 'role:'.User::ROLE_ADMIN_GUDANG, 'throttle:warehouse-actions'])
        ->group(function (): void {
            Route::get('/', [AdminGudangProductController::class, 'index']);
            Route::post('/', [AdminGudangProductController::class, 'store']);
            Route::get('/{id}', [AdminGudangProductController::class, 'show'])->whereNumber('id');
            Route::patch('/{id}', [AdminGudangProductController::class, 'update'])->whereNumber('id');
            Route::delete('/{id}', [AdminGudangProductController::class, 'destroy'])->whereNumber('id');
        });

    // Barang gudang: lihat qty + sesuaikan qty saja (tanpa harga/modal).
    Route::prefix('warehouse/products')
        ->middleware(['auth:sanctum', 'auth.session_valid', 'role:'.User::ROLE_WAREHOUSE, 'throttle:warehouse-actions'])
        ->group(function (): void {
            Route::get('/', [WarehouseProductController::class, 'index']);
            Route::get('/{id}', [WarehouseProductController::class, 'show'])->whereNumber('id');
            Route::post('/{id}/adjust-qty', [WarehouseProductController::class, 'adjustQty'])->whereNumber('id');
        });

    // Checklist gudang: daftar/detail untuk gudang + admin (pantau),
    // mutasi centang/selesai/buka lagi khusus gudang.
    Route::prefix('warehouse/checklists')
        ->middleware(['auth:sanctum', 'auth.session_valid', 'role:'.User::ROLE_WAREHOUSE.','.User::ROLE_ADMIN_GUDANG.','.User::ROLE_ADMINISTRATOR])
        ->group(function (): void {
            Route::get('/', [WarehouseChecklistController::class, 'index']);
            Route::get('/{orderId}', [WarehouseChecklistController::class, 'show'])->whereNumber('orderId');

            // Mutasi hanya gudang lokasi ambil terkait: warehouse =
            // lokasi store, admin_gudang = gudang luarnya (ditegakkan
            // WarehouseChecklistService per checklist lokasi).
            Route::middleware(['role:'.User::ROLE_WAREHOUSE.','.User::ROLE_ADMIN_GUDANG, 'throttle:warehouse-actions'])->group(function (): void {
                Route::patch('/{orderId}/items/{itemId}', [WarehouseChecklistController::class, 'updateItem'])
                    ->whereNumber(['orderId', 'itemId']);
                Route::post('/{orderId}/complete', [WarehouseChecklistController::class, 'complete'])->whereNumber('orderId');
                Route::post('/{orderId}/reopen', [WarehouseChecklistController::class, 'reopen'])->whereNumber('orderId');
            });
        });
});
