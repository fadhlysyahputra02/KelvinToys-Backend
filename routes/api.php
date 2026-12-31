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
use App\Http\Controllers\Api\V1\Admin\StockLocationController;
use App\Http\Controllers\Api\V1\Admin\StockOperationController;
use App\Http\Controllers\Api\V1\Admin\StockTransferController;
use App\Http\Controllers\Api\V1\Admin\UnifiedProductController;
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
use App\Http\Controllers\Api\V1\RealtimeConfigController;
use App\Http\Controllers\Api\V1\RecoveryController;
use App\Http\Controllers\Api\V1\ReturnController;
use App\Http\Controllers\Api\V1\SaleController;
use App\Http\Controllers\Api\V1\StockMovementController;
use App\Http\Controllers\Api\V1\Warehouse\WarehouseChecklistController;
use App\Http\Controllers\Api\V1\QtyApprovalController;
use App\Http\Controllers\Api\V1\StockTransferOrderController;
use App\Models\User;
use App\Support\ApiResponse;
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
            Route::get('/movements', [StockMovementController::class, 'index']);
            Route::get('/transfers', [StockTransferController::class, 'index']);
            Route::post('/transfers', fn () => ApiResponse::error('TRANSFER_FLOW_CHANGED', 'Transfer langsung instan sudah dihapus. Gunakan mutasi gudang luar ke Store bertahap lewat /api/v1/stock-transfer-orders/mutations.', 410));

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
            Route::delete('/{id}', [OrderController::class, 'destroy'])->whereNumber('id');
            Route::post('/{id}/confirm', [OrderController::class, 'confirm'])->whereNumber('id');
            Route::put('/{id}/hold-line', [DraftHoldController::class, 'setHoldLine'])->whereNumber('id');
            Route::post('/{id}/hold/heartbeat', [DraftHoldController::class, 'heartbeat'])->whereNumber('id');
            Route::post('/{id}/hold/release', [DraftHoldController::class, 'release'])->whereNumber('id');
            Route::post('/{id}/hold/reacquire', [DraftHoldController::class, 'reacquire'])->whereNumber('id');
        });

    Route::prefix('admin/orders')
        ->middleware(['auth:sanctum', 'auth.session_valid', 'role:'.User::ROLE_ADMINISTRATOR, 'throttle:admin-sensitive'])
        ->group(function (): void {
            Route::delete('/{id}', [AdminOrderController::class, 'destroy'])->whereNumber('id');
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

    // Konfigurasi realtime untuk klien login (semua role): app key Reverb
    // mengikuti konfigurasi server saat ini, bukan tertanam di build klien.
    Route::middleware(['auth:sanctum', 'auth.session_valid'])
        ->get('/realtime-config', RealtimeConfigController::class);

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

    // Akun karyawan multi-akses (sales dan/atau admin_gudang dalam
    // satu akun) dikelola admin utama toko yang sama. Role gudang
    // lama (warehouse) sudah dihapus; akunnya menjadi admin_gudang.
    Route::prefix('admin/employees')
        ->middleware(['auth:sanctum', 'auth.session_valid', 'role:'.User::ROLE_ADMINISTRATOR, 'throttle:admin-sensitive'])
        ->group(function (): void {
            Route::get('/', [EmployeeController::class, 'index']);
            Route::post('/', [EmployeeController::class, 'store']);
            Route::patch('/{id}', [EmployeeController::class, 'update'])->whereNumber('id');
            Route::post('/{id}/reset-password', [EmployeeController::class, 'resetPassword'])->whereNumber('id');
            Route::post('/{id}/reset-session', [EmployeeController::class, 'resetSession'])->whereNumber('id');
            Route::delete('/{id}', [EmployeeController::class, 'destroy'])->whereNumber('id');
        });

    // Koreksi qty gudang luar oleh admin_gudang terikat: berapapun
    // perubahannya wajib persetujuan admin utama (alasan wajib),
    // stok belum berubah selama menunggu. Tidak boleh di bawah
    // reservasi pesanan/hold/mutasi, tidak boleh menghapus baris
    // (DELETE 410) maupun mengoreksi qty menjadi 0 (422).
    Route::prefix('admin-gudang/products')
        ->middleware(['auth:sanctum', 'auth.session_valid', 'role:'.User::ROLE_ADMIN_GUDANG, 'throttle:warehouse-actions'])
        ->group(function (): void {
            Route::get('/', [AdminGudangProductController::class, 'index']);
            Route::post('/', [AdminGudangProductController::class, 'store']);
            Route::get('/{id}', [AdminGudangProductController::class, 'show'])->whereNumber('id');
            Route::patch('/{id}', [AdminGudangProductController::class, 'update'])->whereNumber('id');
            Route::delete('/{id}', [AdminGudangProductController::class, 'destroy'])->whereNumber('id');
        });

    // Role gudang lama (warehouse) sudah dihapus. Endpoint lamanya
    // ditolak eksplisit 410 agar aplikasi lama mendapat pesan jelas,
    // bukan 404 membingungkan; akun gudang lama sudah menjadi
    // admin_gudang lewat migrasi dan dikelola lewat admin/employees.
    Route::middleware(['auth:sanctum', 'auth.session_valid'])->any('/admin/warehouse-users/{any?}', fn () => ApiResponse::error(
        'ROLE_WAREHOUSE_REMOVED',
        'Role gudang lama sudah dihapus. Akun gudang kini admin_gudang dan dikelola lewat menu karyawan.',
        410,
    ))->where('any', '.*');
    Route::middleware(['auth:sanctum', 'auth.session_valid'])->any('/warehouse/products/{any?}', fn () => ApiResponse::error(
        'ROLE_WAREHOUSE_REMOVED',
        'Role gudang lama sudah dihapus. Stok gudang luar dikelola admin_gudang lewat menu admin gudang, stok store oleh admin utama.',
        410,
    ))->where('any', '.*');

    // Alur lama pengajuan admin_gudang + persetujuan ditutup. Mutasi
    // admin gudang kini lewat stock-transfer-orders/mutations di bawah.
    Route::middleware(['auth:sanctum', 'auth.session_valid'])->any('/warehouse-transfer-requests/{any?}', fn () => ApiResponse::error('TRANSFER_FLOW_CHANGED', 'Pengajuan pindah stok admin gudang sudah dihapus. Mutasi dibuat admin utama/admin gudang asal lewat /api/v1/stock-transfer-orders/mutations.', 410))->where('any', '.*');
    Route::middleware(['auth:sanctum', 'auth.session_valid'])->any('/admin/warehouse-transfer-requests/{any?}', fn () => ApiResponse::error('TRANSFER_FLOW_CHANGED', 'Persetujuan perpindahan sudah dihapus. Gunakan riwayat transfer antar gudang.', 410))->where('any', '.*');

    // Transfer antar gudang bertahap + riwayat khusus.
    Route::prefix('stock-transfer-orders')
        ->middleware(['auth:sanctum', 'auth.session_valid', 'role:'.User::ROLE_ADMINISTRATOR.','.User::ROLE_ADMIN_GUDANG])
        ->group(function (): void {
            Route::get('/', [StockTransferOrderController::class, 'index']);
            Route::get('/{id}', [StockTransferOrderController::class, 'show'])->whereNumber('id');
            // Kirim Store -> gudang luar hanya admin utama. Path lama
            // supplier-inbounds dipertahankan sebagai alias kompatibel.
            Route::middleware(['role:'.User::ROLE_ADMINISTRATOR, 'throttle:admin-sensitive'])->group(function (): void {
                Route::post('/store-to-warehouse', [StockTransferOrderController::class, 'storeSupplierInbound']);
                Route::post('/supplier-inbounds', [StockTransferOrderController::class, 'storeSupplierInbound']);
            });
            // Mutasi gudang luar -> Store multi-item: admin utama, atau
            // admin gudang hanya dari gudang tugasnya (ditegakkan di
            // service). POST / alias bertipe untuk payload yang sama.
            // Batal: admin utama kapan pun sebelum selesai; pembuat
            // admin gudang hanya sebelum checklist penyerahan.
            Route::middleware(['throttle:warehouse-actions'])->group(function (): void {
                Route::post('/', [StockTransferOrderController::class, 'store']);
                Route::post('/mutations', [StockTransferOrderController::class, 'storeMutation']);
                Route::post('/{id}/cancel', [StockTransferOrderController::class, 'cancel'])->whereNumber('id');
                Route::post('/{id}/handover', [StockTransferOrderController::class, 'handover'])->whereNumber('id');
                Route::post('/{id}/receive', [StockTransferOrderController::class, 'receive'])->whereNumber('id');
            });
        });

    // Persetujuan perubahan qty admin gudang: admin utama melihat
    // dan memutuskan semua pengajuan tokonya; admin gudang melihat
    // status pengajuannya sendiri.
    Route::prefix('qty-approvals')
        ->middleware(['auth:sanctum', 'auth.session_valid', 'role:'.User::ROLE_ADMINISTRATOR.','.User::ROLE_ADMIN_GUDANG])
        ->group(function (): void {
            Route::get('/', [QtyApprovalController::class, 'index']);
            Route::get('/{id}', [QtyApprovalController::class, 'show'])->whereNumber('id');
        });
    Route::prefix('admin/qty-approvals')
        ->middleware(['auth:sanctum', 'auth.session_valid', 'role:'.User::ROLE_ADMINISTRATOR, 'throttle:admin-sensitive'])
        ->group(function (): void {
            Route::post('/{id}/approve', [QtyApprovalController::class, 'approve'])->whereNumber('id');
            Route::post('/{id}/reject', [QtyApprovalController::class, 'reject'])->whereNumber('id');
        });

    // Riwayat pergerakan stok admin_gudang: hanya gudang luarnya.
    Route::prefix('admin-gudang')
        ->middleware(['auth:sanctum', 'auth.session_valid', 'role:'.User::ROLE_ADMIN_GUDANG, 'throttle:warehouse-actions'])
        ->group(function (): void {
            Route::get('/stock-movements', [StockMovementController::class, 'index']);
        });

    // Checklist pengambilan per lokasi: admin utama semua lokasi,
    // admin_gudang hanya gudang luar yang ditugaskan kepadanya.
    // Path kanonis /checklists; /warehouse/checklists dipertahankan
    // sebagai alias kompatibilitas aplikasi terpasang dengan
    // otorisasi yang sama (role warehouse lama tetap ditolak).
    foreach (['checklists', 'warehouse/checklists'] as $checklistPrefix) {
        Route::prefix($checklistPrefix)
            ->middleware(['auth:sanctum', 'auth.session_valid', 'role:'.User::ROLE_ADMIN_GUDANG.','.User::ROLE_ADMINISTRATOR])
            ->group(function (): void {
                Route::get('/', [WarehouseChecklistController::class, 'index']);
                Route::get('/{orderId}', [WarehouseChecklistController::class, 'show'])->whereNumber('orderId');
                Route::middleware(['throttle:warehouse-actions'])->group(function (): void {
                    Route::patch('/{orderId}/items/{itemId}', [WarehouseChecklistController::class, 'updateItem'])
                        ->whereNumber(['orderId', 'itemId']);
                    Route::post('/{orderId}/complete', [WarehouseChecklistController::class, 'complete'])->whereNumber('orderId');
                    Route::post('/{orderId}/reopen', [WarehouseChecklistController::class, 'reopen'])->whereNumber('orderId');
                });
            });
    }
});
