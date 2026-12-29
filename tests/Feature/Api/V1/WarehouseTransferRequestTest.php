<?php

namespace Tests\Feature\Api\V1;

use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\Product;
use App\Models\ProductStockLocation;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\Store;
use App\Models\User;
use App\Models\WarehouseTransferRequest;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Permintaan pindah stok gudang luar -> store oleh admin_gudang
 * dengan persetujuan admin utama. Stok belum bergerak selagi
 * pending, tidak melebihi stok tersedia asal saat diajukan maupun
 * saat disetujui, tidak bisa ditinjau dua kali, terisolasi per
 * store/gudang, ternotifikasi, dan riwayatnya narasi manusia.
 * Transfer langsung dua arah admin utama tetap jalan.
 */
class WarehouseTransferRequestTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private User $admin;

    private User $sales;

    private User $adminGudang;

    private string $adminToken;

    private string $salesToken;

    private string $agToken;

    private StockLocation $storeLocation;

    private StockLocation $external;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = Store::query()->orderBy('id')->firstOrFail();
        $this->admin = User::factory()->administrator()->inStore($this->store)
            ->create(['name' => 'Admin Utama', 'username' => 'admin_utama_req']);
        $this->sales = User::factory()->sales()->inStore($this->store)->create();

        $response = $this->as($this->admin->createToken('admin')->plainTextToken)
            ->getJson('/api/v1/admin/stock-locations')->assertOk();
        $storeRow = collect($response->json('data.items'))->firstWhere('type', 'store');
        $this->assertNotNull($storeRow);
        $this->storeLocation = StockLocation::query()->findOrFail($storeRow['id']);

        $this->external = StockLocation::withoutGlobalScopes()->create([
            'store_id' => $this->store->id,
            'type' => StockLocation::TYPE_EXTERNAL,
            'name' => 'Gudang Belakang',
            'is_active' => true,
        ]);
        $this->adminGudang = User::factory()->adminGudang($this->external->id)->inStore($this->store)
            ->create(['name' => 'Admin Gudang Belakang', 'username' => 'ag_req']);

        $this->adminToken = $this->admin->createToken('admin')->plainTextToken;
        $this->salesToken = $this->sales->createToken('sales')->plainTextToken;
        $this->agToken = $this->adminGudang->createToken('ag')->plainTextToken;
    }

    private function as(string $token): static
    {
        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $this->defaultCookies = [];
        $this->flushSession();

        return $this->withToken($token);
    }

    private function makeProduct(
        string $code,
        int $storeQty,
        int $externalQty,
        ?Store $store = null,
        ?StockLocation $external = null,
    ): Product {
        $store ??= $this->store;
        $external ??= $this->external;
        $product = new Product;
        $product->forceFill([
            'store_id' => $store->id,
            'item_code' => $code,
            'name' => 'Barang '.$code,
            'normalized_name' => Product::normalizeName('Barang '.$code),
            'pieces_per_box' => 12,
            'selling_price_piece' => '10000',
            'selling_price_box' => '110000',
            'latest_cost_piece' => '6000',
            'sellable_stock' => $storeQty + $externalQty,
            'reserved_stock' => 0,
            'unsellable_stock' => 0,
            'is_active' => true,
            'version' => 1,
            'inventory_revision' => 1,
            'has_stock_history' => true,
        ])->save();

        $storeLocation = $store->id === $this->store->id
            ? $this->storeLocation
            : StockLocation::withoutGlobalScopes()
                ->where('store_id', $store->id)
                ->where('type', StockLocation::TYPE_STORE)
                ->firstOrFail();
        foreach ([$storeLocation->id => $storeQty, $external->id => $externalQty] as $locationId => $qty) {
            ProductStockLocation::withoutGlobalScopes()->create([
                'store_id' => $store->id,
                'product_id' => $product->id,
                'stock_location_id' => $locationId,
                'quantity_pieces' => $qty,
                'reserved_pieces' => 0,
            ]);
        }

        return $product->refresh();
    }

    private function locationQty(Product $product, StockLocation $location): int
    {
        return (int) ProductStockLocation::withoutGlobalScopes()
            ->where('product_id', $product->id)
            ->where('stock_location_id', $location->id)
            ->value('quantity_pieces');
    }

    private function createRequest(Product $product, int $qty, ?string $reason = 'Store mulai kosong'): int
    {
        $response = $this->as($this->agToken)->postJson('/api/v1/warehouse-transfer-requests', [
            'product_id' => $product->id,
            'quantity_pieces' => $qty,
            'reason' => $reason,
        ])->assertCreated();

        return (int) $response->json('data.id');
    }

    private function notificationsFor(User $user, string $type): int
    {
        return AppNotification::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->where('type', $type)
            ->count();
    }

    public function test_create_pending_contract_stock_not_moved_and_admin_notified(): void
    {
        $product = $this->makeProduct('WTR-001', storeQty: 5, externalQty: 15);

        $created = $this->as($this->agToken)->postJson('/api/v1/warehouse-transfer-requests', [
            'product_id' => $product->id,
            'quantity_pieces' => 6,
            'reason' => 'Store mulai kosong',
            // Field gudang dari body tidak boleh menentukan asal.
            'from_stock_location_id' => $this->storeLocation->id,
        ])->assertCreated()
            ->assertJsonPath('data.product_id', $product->id)
            ->assertJsonPath('data.product_name', 'Barang WTR-001')
            ->assertJsonPath('data.product_code', 'WTR-001')
            ->assertJsonPath('data.from_stock_location_id', $this->external->id)
            ->assertJsonPath('data.from_location_name', 'Gudang Belakang')
            ->assertJsonPath('data.to_stock_location_id', $this->storeLocation->id)
            ->assertJsonPath('data.to_location_name', $this->storeLocation->name)
            ->assertJsonPath('data.quantity_pieces', 6)
            ->assertJsonPath('data.reason', 'Store mulai kosong')
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.requested_by.id', $this->adminGudang->id)
            ->assertJsonPath('data.requested_by.name', 'Admin Gudang Belakang')
            ->assertJsonPath('data.requested_by.username', 'ag_req')
            ->assertJsonPath('data.reviewed_by', null)
            ->assertJsonPath('data.reviewed_at', null);
        $this->assertNotNull($created->json('data.created_at'));
        $this->assertSame($created->json('data.id'), $created->json('data.request.id'));
        $requestId = (int) $created->json('data.id');

        // Stok belum bergerak selagi pending.
        $this->assertSame(5, $this->locationQty($product, $this->storeLocation));
        $this->assertSame(15, $this->locationQty($product, $this->external));
        $this->assertSame(20, (int) $product->fresh()->sellable_stock);
        $this->assertSame(0, StockMovement::withoutGlobalScopes()->where('product_id', $product->id)->count());

        // Admin utama ternotifikasi, pengaju tidak.
        $this->assertSame(1, $this->notificationsFor($this->admin, 'warehouse_transfer_request.created'));
        $this->assertSame(0, $this->notificationsFor($this->adminGudang, 'warehouse_transfer_request.created'));
        $notification = AppNotification::withoutGlobalScopes()
            ->where('user_id', $this->admin->id)
            ->where('type', 'warehouse_transfer_request.created')
            ->firstOrFail();
        $this->assertSame('warehouse_transfer_request', $notification->target_type);
        $this->assertSame($requestId, (int) $notification->target_id);
        $this->assertStringContainsString('Admin Gudang Belakang mengajukan pindah 6 pcs', $notification->body);

        // Daftar: admin_gudang gudangnya, admin utama tokonya,
        // filter status bekerja, data berupa array.
        foreach ([$this->agToken, $this->adminToken] as $token) {
            $list = $this->as($token)->getJson('/api/v1/warehouse-transfer-requests')->assertOk();
            $this->assertCount(1, $list->json('data'));
            $this->assertSame($requestId, $list->json('data.0.id'));
            $this->assertSame('pending', $list->json('data.0.status'));
            $this->as($token)->getJson('/api/v1/warehouse-transfer-requests?status=pending')
                ->assertOk()->assertJsonCount(1, 'data');
            $this->as($token)->getJson('/api/v1/warehouse-transfer-requests?status=approved')
                ->assertOk()->assertJsonCount(0, 'data');
        }
        $this->as($this->adminToken)->getJson('/api/v1/warehouse-transfer-requests?status=aneh')
            ->assertStatus(422);

        // Reason opsional.
        $noReason = $this->as($this->agToken)->postJson('/api/v1/warehouse-transfer-requests', [
            'product_id' => $product->id,
            'quantity_pieces' => 1,
        ])->assertCreated()->assertJsonPath('data.reason', null);
        $this->assertSame('pending', $noReason->json('data.status'));
    }

    public function test_create_cannot_exceed_available_after_reservation(): void
    {
        // Store 2 + gudang 10; order confirmed 8 mengalokasikan
        // store 2 lalu gudang 6, tersedia gudang tinggal 4.
        $product = $this->makeProduct('WTR-002', storeQty: 2, externalQty: 10);
        $draft = $this->as($this->salesToken)->postJson('/api/v1/orders', [
            'idempotency_key' => 'wtr-draft-'.Str::lower(Str::random(10)),
            'customer_name' => 'Pelanggan Uji',
            'items' => [['product_id' => $product->id, 'input_quantity' => 8, 'input_unit' => 'pcs']],
        ])->assertCreated();
        $this->as($this->salesToken)->postJson('/api/v1/orders/'.$draft->json('data.order.id').'/confirm', [
            'idempotency_key' => 'wtr-confirm-'.Str::lower(Str::random(10)),
            'version' => 1,
        ])->assertOk();

        $this->as($this->agToken)->postJson('/api/v1/warehouse-transfer-requests', [
            'product_id' => $product->id,
            'quantity_pieces' => 5,
        ])->assertStatus(422)
            ->assertJsonPath('error.code', 'INSUFFICIENT_AVAILABLE_STOCK')
            ->assertJsonPath('error.details.from_stock_location_id', $this->external->id)
            ->assertJsonPath('error.details.to_stock_location_id', $this->storeLocation->id)
            ->assertJsonPath('error.details.physical_pieces', 10)
            ->assertJsonPath('error.details.reserved_pieces', 6)
            ->assertJsonPath('error.details.available_pieces', 4)
            ->assertJsonPath('error.details.requested_pieces', 5);
        $this->assertSame(0, WarehouseTransferRequest::withoutGlobalScopes()->count());

        // Tepat sebesar tersedia boleh diajukan, stok tetap.
        $this->createRequest($product, 4);
        $this->assertSame(2, $this->locationQty($product, $this->storeLocation));
        $this->assertSame(10, $this->locationQty($product, $this->external));
    }

    public function test_approve_moves_stock_total_unchanged_double_review_rejected(): void
    {
        // 12.01 UTC = 19.01 WIB.
        $this->travelTo(CarbonImmutable::create(2026, 12, 29, 12, 1, 19, 'UTC'));
        $product = $this->makeProduct('WTR-003', storeQty: 5, externalQty: 15);
        $requestId = $this->createRequest($product, 6);

        $approved = $this->as($this->adminToken)
            ->postJson("/api/v1/admin/warehouse-transfer-requests/{$requestId}/approve")
            ->assertOk()
            ->assertJsonPath('data.id', $requestId)
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.reviewed_by.id', $this->admin->id)
            ->assertJsonPath('data.reviewed_by.name', 'Admin Utama')
            ->assertJsonPath('data.requested_by.id', $this->adminGudang->id);
        $this->assertNotNull($approved->json('data.reviewed_at'));
        $this->assertNotNull($approved->json('data.stock_transfer_id'));

        $this->assertSame(11, $this->locationQty($product, $this->storeLocation));
        $this->assertSame(9, $this->locationQty($product, $this->external));
        $this->assertSame(20, (int) $product->fresh()->sellable_stock);

        // Pengaju ternotifikasi hasil persetujuan.
        $this->assertSame(1, $this->notificationsFor($this->adminGudang, 'warehouse_transfer_request.approved'));

        // Double approve dan reject sesudah approve ditolak 422,
        // stok tidak bergerak lagi.
        foreach (['approve', 'reject'] as $action) {
            $this->as($this->adminToken)
                ->postJson("/api/v1/admin/warehouse-transfer-requests/{$requestId}/{$action}")
                ->assertStatus(422)
                ->assertJsonPath('error.code', 'WAREHOUSE_TRANSFER_REQUEST_NOT_PENDING')
                ->assertJsonPath('error.details.status', 'approved');
        }
        $this->assertSame(11, $this->locationQty($product, $this->storeLocation));
        $this->assertSame(9, $this->locationQty($product, $this->external));
        $this->assertSame(1, $this->notificationsFor($this->adminGudang, 'warehouse_transfer_request.approved'));

        // Riwayat admin utama + admin_gudang: satu event transfer
        // narasi pengaju + penyetuju + sisa kedua lokasi + WIB.
        foreach ([
            [$this->adminToken, '/api/v1/admin/inventory/movements'],
            [$this->agToken, '/api/v1/admin-gudang/stock-movements'],
        ] as [$token, $path]) {
            $history = $this->as($token)->getJson(
                $path.'?product_id='.$product->id.'&movement_type=transfer'
            )->assertOk()->assertJsonPath('data.pagination.total', 1);
            $event = $history->json('data.items.0');
            $this->assertSame('warehouse_to_store', $event['transfer_direction']);
            $this->assertSame($requestId, $event['warehouse_transfer_request_id']);
            $this->assertSame($this->adminGudang->id, $event['requested_by']['id']);
            $this->assertSame($this->admin->id, $event['reviewed_by']['id']);
            $this->assertSame(15, $event['from_balance_before']);
            $this->assertSame(9, $event['from_balance_after']);
            $this->assertSame(5, $event['to_balance_before']);
            $this->assertSame(11, $event['to_balance_after']);
            $this->assertSame(20, $event['total_after']);
            $this->assertSame(
                'Admin Gudang Belakang mengajukan pindah 6 pcs Barang WTR-003 (WTR-003) '
                .'dari Stock Gudang Luar Gudang Belakang ke Stock Gudang Store; '
                .'Admin Utama menyetujui dan memindahkannya. '
                .'Sisa Stock Gudang Luar Gudang Belakang: 9 pcs; '
                .'sisa Stock Gudang Store: 11 pcs. '
                .'29 Desember 2026 pukul 19.01 WIB.',
                $event['narrative'],
            );
        }

        $this->assertSame(1, AuditLog::withoutGlobalScopes()
            ->where('action', 'warehouse_transfer_request.approved')
            ->where('entity_id', $requestId)
            ->count());
    }

    public function test_reject_keeps_stock_double_review_rejected_and_history_recorded(): void
    {
        $this->travelTo(CarbonImmutable::create(2026, 12, 29, 12, 1, 19, 'UTC'));
        $product = $this->makeProduct('WTR-004', storeQty: 5, externalQty: 15);
        $requestId = $this->createRequest($product, 6);

        $this->as($this->adminToken)
            ->postJson("/api/v1/admin/warehouse-transfer-requests/{$requestId}/reject", [
                'reason' => 'Stok gudang masih dibutuhkan',
            ])->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.reason', 'Store mulai kosong')
            ->assertJsonPath('data.review_reason', 'Stok gudang masih dibutuhkan')
            ->assertJsonPath('data.reviewed_by.id', $this->admin->id)
            ->assertJsonPath('data.stock_transfer_id', null);

        $this->assertSame(5, $this->locationQty($product, $this->storeLocation));
        $this->assertSame(15, $this->locationQty($product, $this->external));
        $this->assertSame(20, (int) $product->fresh()->sellable_stock);
        $this->assertSame(1, $this->notificationsFor($this->adminGudang, 'warehouse_transfer_request.rejected'));

        foreach (['reject', 'approve'] as $action) {
            $this->as($this->adminToken)
                ->postJson("/api/v1/admin/warehouse-transfer-requests/{$requestId}/{$action}")
                ->assertStatus(422)
                ->assertJsonPath('error.code', 'WAREHOUSE_TRANSFER_REQUEST_NOT_PENDING')
                ->assertJsonPath('error.details.status', 'rejected');
        }
        $this->assertSame(15, $this->locationQty($product, $this->external));

        // Riwayat: event penolakan delta 0, narasi jelas, tanpa
        // pasangan transfer.
        $history = $this->as($this->adminToken)->getJson(
            '/api/v1/admin/inventory/movements?product_id='.$product->id
        )->assertOk()->assertJsonPath('data.pagination.total', 1);
        $event = $history->json('data.items.0');
        $this->assertSame('warehouse_transfer_rejected', $event['type']);
        $this->assertSame('Permintaan transfer ditolak', $event['label']);
        $this->assertSame(6, $event['quantity']);
        $this->assertSame(0, $event['quantity_delta']);
        $this->assertSame('warehouse_to_store', $event['transfer_direction']);
        $this->assertSame($requestId, $event['warehouse_transfer_request_id']);
        $this->assertSame(15, $event['from_balance_before']);
        $this->assertSame(15, $event['from_balance_after']);
        $this->assertSame(5, $event['to_balance_before']);
        $this->assertSame(5, $event['to_balance_after']);
        $this->assertSame(20, $event['total_after']);
        $this->assertSame(
            'Admin Gudang Belakang mengajukan pindah 6 pcs Barang WTR-004 (WTR-004) '
            .'dari Stock Gudang Luar Gudang Belakang ke Stock Gudang Store; '
            .'Admin Utama menolak permintaan itu sehingga stok tidak bergerak. '
            .'Sisa Stock Gudang Luar Gudang Belakang: 15 pcs; '
            .'sisa Stock Gudang Store: 5 pcs. '
            .'Alasan penolakan: Stok gudang masih dibutuhkan. '
            .'29 Desember 2026 pukul 19.01 WIB.',
            $event['narrative'],
        );

        // Admin_gudang melihat event penolakan gudangnya juga.
        $own = $this->as($this->agToken)->getJson(
            '/api/v1/admin-gudang/stock-movements?product_id='.$product->id
        )->assertOk()->assertJsonPath('data.pagination.total', 1);
        $this->assertSame($event['narrative'], $own->json('data.items.0.narrative'));

        $audit = AuditLog::withoutGlobalScopes()
            ->where('action', 'warehouse_transfer_request.rejected')
            ->where('entity_id', $requestId)
            ->firstOrFail();
        $this->assertSame('Stok gudang masih dibutuhkan', $audit->changes['review_reason']);
        $this->assertSame(15, $audit->changes['from_balance']);
        $this->assertSame(5, $audit->changes['to_balance']);
    }

    public function test_approve_rechecks_available_stock_and_stays_pending(): void
    {
        $product = $this->makeProduct('WTR-005', storeQty: 5, externalQty: 15);
        $requestId = $this->createRequest($product, 12);

        // Selagi pending admin utama menarik langsung 6 ke store
        // (transfer dua arah lama tetap jalan): gudang tinggal 9,
        // permintaan 12 tidak lagi cukup tersedia.
        $this->as($this->adminToken)->postJson('/api/v1/admin/inventory/transfers', [
            'product_id' => $product->id,
            'to_stock_location_id' => $this->external->id,
            'quantity_pieces' => 6,
            'direction' => 'warehouse_to_store',
            'reason' => 'Tarik langsung admin utama',
        ])->assertCreated();
        $this->assertSame(9, $this->locationQty($product, $this->external));

        $this->as($this->adminToken)
            ->postJson("/api/v1/admin/warehouse-transfer-requests/{$requestId}/approve")
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INSUFFICIENT_AVAILABLE_STOCK')
            ->assertJsonPath('error.details.available_pieces', 9)
            ->assertJsonPath('error.details.requested_pieces', 12);

        // Tetap pending, stok tidak bergerak, belum ternotifikasi.
        $this->assertSame(
            'pending',
            WarehouseTransferRequest::withoutGlobalScopes()->findOrFail($requestId)->status,
        );
        $this->assertSame(11, $this->locationQty($product, $this->storeLocation));
        $this->assertSame(9, $this->locationQty($product, $this->external));
        $this->assertSame(0, $this->notificationsFor($this->adminGudang, 'warehouse_transfer_request.approved'));

        // Stok dikembalikan ke gudang, persetujuan berikutnya jalan.
        $this->as($this->adminToken)->postJson('/api/v1/admin/inventory/transfers', [
            'product_id' => $product->id,
            'to_stock_location_id' => $this->external->id,
            'quantity_pieces' => 6,
            'reason' => 'Kembalikan ke gudang luar',
        ])->assertCreated();
        $this->as($this->adminToken)
            ->postJson("/api/v1/admin/warehouse-transfer-requests/{$requestId}/approve")
            ->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertSame(17, $this->locationQty($product, $this->storeLocation));
        $this->assertSame(3, $this->locationQty($product, $this->external));
        $this->assertSame(20, (int) $product->fresh()->sellable_stock);
    }

    public function test_role_gates_and_store_warehouse_isolation(): void
    {
        $product = $this->makeProduct('WTR-006', storeQty: 5, externalQty: 15);
        $requestId = $this->createRequest($product, 3);

        // Hanya admin_gudang yang mengajukan; hanya admin utama
        // yang meninjau; sales tidak melihat daftar.
        foreach ([$this->adminToken, $this->salesToken] as $token) {
            $this->as($token)->postJson('/api/v1/warehouse-transfer-requests', [
                'product_id' => $product->id,
                'quantity_pieces' => 1,
            ])->assertForbidden();
        }
        foreach ([$this->agToken, $this->salesToken] as $token) {
            foreach (['approve', 'reject'] as $action) {
                $this->as($token)
                    ->postJson("/api/v1/admin/warehouse-transfer-requests/{$requestId}/{$action}")
                    ->assertForbidden();
            }
        }
        $this->as($this->salesToken)->getJson('/api/v1/warehouse-transfer-requests')->assertForbidden();

        // Admin gudang gudang lain (toko sama) tidak melihat
        // permintaan gudang ini.
        $otherExternal = StockLocation::withoutGlobalScopes()->create([
            'store_id' => $this->store->id,
            'type' => StockLocation::TYPE_EXTERNAL,
            'name' => 'Gudang Samping',
            'is_active' => true,
        ]);
        $otherAg = User::factory()->adminGudang($otherExternal->id)->inStore($this->store)
            ->create(['username' => 'ag_samping_req']);
        $this->as($otherAg->createToken('ag2')->plainTextToken)
            ->getJson('/api/v1/warehouse-transfer-requests')
            ->assertOk()->assertJsonCount(0, 'data');

        // Admin gudang belum terikat ditolak mengajukan/melihat.
        $unbound = User::factory()->adminGudang(null)->inStore($this->store)
            ->create(['username' => 'ag_belum_terikat_req']);
        $unboundToken = $unbound->createToken('ag3')->plainTextToken;
        $this->as($unboundToken)->postJson('/api/v1/warehouse-transfer-requests', [
            'product_id' => $product->id,
            'quantity_pieces' => 1,
        ])->assertForbidden()
            ->assertJsonPath('error.code', 'ADMIN_GUDANG_LOCATION_REQUIRED');
        $this->as($unboundToken)->getJson('/api/v1/warehouse-transfer-requests')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'ADMIN_GUDANG_LOCATION_REQUIRED');

        // Toko lain: daftar kosong, approve/reject 404, barangnya
        // tidak bisa diajukan dari toko ini.
        $storeB = Store::query()->create(['name' => 'Toko B Req', 'is_active' => true]);
        $adminB = User::factory()->administrator()->inStore($storeB)
            ->create(['username' => 'admin_toko_b_req']);
        $adminBToken = $adminB->createToken('admin-b')->plainTextToken;
        $this->as($adminBToken)->getJson('/api/v1/admin/stock-locations')->assertOk();
        $externalB = StockLocation::withoutGlobalScopes()->create([
            'store_id' => $storeB->id,
            'type' => StockLocation::TYPE_EXTERNAL,
            'name' => 'Gudang Toko B',
            'is_active' => true,
        ]);
        $productB = $this->makeProduct('WTR-B01', storeQty: 5, externalQty: 5, store: $storeB, external: $externalB);

        $this->as($adminBToken)->getJson('/api/v1/warehouse-transfer-requests')
            ->assertOk()->assertJsonCount(0, 'data');
        foreach (['approve', 'reject'] as $action) {
            $this->as($adminBToken)
                ->postJson("/api/v1/admin/warehouse-transfer-requests/{$requestId}/{$action}")
                ->assertNotFound();
        }
        $this->as($this->agToken)->postJson('/api/v1/warehouse-transfer-requests', [
            'product_id' => $productB->id,
            'quantity_pieces' => 1,
        ])->assertNotFound();

        // Permintaan asli masih pending dan stok utuh.
        $this->assertSame(
            'pending',
            WarehouseTransferRequest::withoutGlobalScopes()->findOrFail($requestId)->status,
        );
        $this->assertSame(15, $this->locationQty($product, $this->external));
        $this->assertSame(5, $this->locationQty($productB, $externalB));
    }

    public function test_migration_up_rerun_and_partial_index_resume(): void
    {
        $migration = require database_path(
            'migrations/2026_12_29_200000_create_warehouse_transfer_requests_table.php'
        );

        // Keadaan selesai: up() ulang no-op.
        $migration->up();
        $this->assertTrue(Schema::hasTable('warehouse_transfer_requests'));
        $this->assertTrue(Schema::hasIndex('warehouse_transfer_requests', 'wtr_store_status_id_idx'));
        $this->assertTrue(Schema::hasForeignKey('warehouse_transfer_requests', ['store_id']));
        $this->assertTrue(Schema::hasForeignKey('warehouse_transfer_requests', ['stock_transfer_id']));

        // Keadaan parsial: index hilang, up() memasangnya lagi.
        Schema::table('warehouse_transfer_requests', function ($table) {
            $table->dropIndex('wtr_store_status_id_idx');
        });
        $this->assertFalse(Schema::hasIndex('warehouse_transfer_requests', 'wtr_store_status_id_idx'));
        $migration->up();
        $this->assertTrue(Schema::hasIndex('warehouse_transfer_requests', 'wtr_store_status_id_idx'));
    }
}
