<?php

namespace Tests\Feature\Api\V1;

use App\Models\Product;
use App\Models\ProductStockLocation;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\Store;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Transfer admin utama dua arah Store <-> Gudang Luar lewat endpoint
 * lama POST /api/v1/admin/inventory/transfers + field direction
 * (store_to_warehouse default perilaku lama / warehouse_to_store).
 * Atomik, tidak melebihi stok tersedia lokasi asal (fisik -
 * reservasi - hold), total agregat tetap, log riwayat narasi
 * manusia, isolasi store, dan admin_gudang tidak bisa bypass
 * persetujuan admin utama lewat endpoint qty lamanya.
 */
class AdminStockTransferTwoWayTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private User $admin;

    private User $sales;

    private string $adminToken;

    private string $salesToken;

    private StockLocation $storeLocation;

    private StockLocation $external;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = Store::query()->orderBy('id')->firstOrFail();
        $this->admin = User::factory()->administrator()->inStore($this->store)
            ->create(['name' => 'Admin Utama', 'username' => 'admin_utama']);
        $this->sales = User::factory()->sales()->inStore($this->store)->create();
        $this->adminToken = $this->admin->createToken('admin')->plainTextToken;
        $this->salesToken = $this->sales->createToken('sales')->plainTextToken;

        $response = $this->as($this->adminToken)->getJson('/api/v1/admin/stock-locations')->assertOk();
        $storeRow = collect($response->json('data.items'))->firstWhere('type', 'store');
        $this->assertNotNull($storeRow);
        $this->storeLocation = StockLocation::query()->findOrFail($storeRow['id']);

        $this->external = StockLocation::withoutGlobalScopes()->create([
            'store_id' => $this->store->id,
            'type' => StockLocation::TYPE_EXTERNAL,
            'name' => 'Gudang Belakang',
            'is_active' => true,
        ]);
    }

    private function as(string $token): static
    {
        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $this->defaultCookies = [];
        $this->flushSession();

        return $this->withToken($token);
    }

    private function key(string $prefix): string
    {
        return $prefix.'-'.Str::lower(Str::random(12));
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

    /** @param array<string, mixed> $overrides */
    private function transferPayload(Product $product, array $overrides = []): array
    {
        return array_merge([
            'product_id' => $product->id,
            'to_stock_location_id' => $this->external->id,
            'quantity_pieces' => 1,
            'reason' => 'Uji transfer dua arah',
        ], $overrides);
    }

    private function confirmOrder(Product $product, int $qty): int
    {
        $draft = $this->as($this->salesToken)->postJson('/api/v1/orders', [
            'idempotency_key' => $this->key('draft'),
            'customer_name' => 'Pelanggan Uji',
            'items' => [['product_id' => $product->id, 'input_quantity' => $qty, 'input_unit' => 'pcs']],
        ])->assertCreated();
        $orderId = (int) $draft->json('data.order.id');
        $this->as($this->salesToken)->postJson("/api/v1/orders/{$orderId}/confirm", [
            'idempotency_key' => $this->key('confirm'),
            'version' => 1,
        ])->assertOk();

        return $orderId;
    }

    public function test_default_and_explicit_store_to_warehouse_keep_old_behaviour(): void
    {
        $product = $this->makeProduct('TWA-001', storeQty: 15, externalQty: 5);

        // Melebihi fisik/tersedia store ditolak, stok tidak bergerak.
        $this->as($this->adminToken)->postJson(
            '/api/v1/admin/inventory/transfers',
            $this->transferPayload($product, ['quantity_pieces' => 16]),
        )->assertStatus(422)
            ->assertJsonPath('error.code', 'INSUFFICIENT_AVAILABLE_STOCK')
            ->assertJsonPath('error.details.direction', 'store_to_warehouse')
            ->assertJsonPath('error.details.from_stock_location_id', $this->storeLocation->id)
            ->assertJsonPath('error.details.available_pieces', 15);
        $this->assertSame(15, $this->locationQty($product, $this->storeLocation));
        $this->assertSame(5, $this->locationQty($product, $this->external));

        // Tanpa direction = perilaku lama store -> gudang luar.
        $this->as($this->adminToken)->postJson(
            '/api/v1/admin/inventory/transfers',
            $this->transferPayload($product, ['quantity_pieces' => 3]),
        )->assertCreated()
            ->assertJsonPath('data.transfer.direction', 'store_to_warehouse')
            ->assertJsonPath('data.transfer.from_stock_location_id', $this->storeLocation->id)
            ->assertJsonPath('data.transfer.to_stock_location_id', $this->external->id)
            ->assertJsonPath('data.transfer.from_balance_before', 15)
            ->assertJsonPath('data.transfer.from_balance_after', 12)
            ->assertJsonPath('data.transfer.to_balance_before', 5)
            ->assertJsonPath('data.transfer.to_balance_after', 8)
            ->assertJsonPath('data.idempotent_replay', false);
        $this->assertSame(12, $this->locationQty($product, $this->storeLocation));
        $this->assertSame(8, $this->locationQty($product, $this->external));
        $this->assertSame(20, (int) $product->fresh()->sellable_stock);

        // Direction eksplisit arah yang sama juga jalan.
        $this->as($this->adminToken)->postJson(
            '/api/v1/admin/inventory/transfers',
            $this->transferPayload($product, [
                'quantity_pieces' => 2,
                'direction' => 'store_to_warehouse',
            ]),
        )->assertCreated()
            ->assertJsonPath('data.transfer.direction', 'store_to_warehouse');
        $this->assertSame(10, $this->locationQty($product, $this->storeLocation));
        $this->assertSame(10, $this->locationQty($product, $this->external));
        $this->assertSame(20, (int) $product->fresh()->sellable_stock);
    }

    public function test_warehouse_to_store_pulls_back_total_unchanged_and_idempotent(): void
    {
        $product = $this->makeProduct('TWA-002', storeQty: 5, externalQty: 15);
        $payload = $this->transferPayload($product, [
            'quantity_pieces' => 6,
            'direction' => 'warehouse_to_store',
            'reason' => 'Turunkan stok ke store',
            'idempotency_key' => $this->key('pull-back'),
        ]);

        $created = $this->as($this->adminToken)
            ->postJson('/api/v1/admin/inventory/transfers', $payload)
            ->assertCreated()
            ->assertJsonPath('data.transfer.direction', 'warehouse_to_store')
            ->assertJsonPath('data.transfer.from_stock_location_id', $this->external->id)
            ->assertJsonPath('data.transfer.to_stock_location_id', $this->storeLocation->id)
            ->assertJsonPath('data.transfer.quantity_pieces', 6)
            ->assertJsonPath('data.transfer.from_balance_before', 15)
            ->assertJsonPath('data.transfer.from_balance_after', 9)
            ->assertJsonPath('data.transfer.to_balance_before', 5)
            ->assertJsonPath('data.transfer.to_balance_after', 11)
            ->assertJsonPath('data.idempotent_replay', false);
        $transferId = (int) $created->json('data.transfer.id');

        $this->assertSame(11, $this->locationQty($product, $this->storeLocation));
        $this->assertSame(9, $this->locationQty($product, $this->external));
        $this->assertSame(20, (int) $product->fresh()->sellable_stock);

        // Replay key + payload sama: transfer sama, stok tidak bergerak.
        $this->as($this->adminToken)->postJson('/api/v1/admin/inventory/transfers', $payload)
            ->assertOk()
            ->assertJsonPath('data.transfer.id', $transferId)
            ->assertJsonPath('data.transfer.direction', 'warehouse_to_store')
            ->assertJsonPath('data.idempotent_replay', true);
        $this->assertSame(11, $this->locationQty($product, $this->storeLocation));
        $this->assertSame(9, $this->locationQty($product, $this->external));

        // Key sama tetapi arah dibalik = payload beda, konflik.
        $flipped = $payload;
        $flipped['direction'] = 'store_to_warehouse';
        $this->as($this->adminToken)->postJson('/api/v1/admin/inventory/transfers', $flipped)
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');
        $this->assertSame(11, $this->locationQty($product, $this->storeLocation));

        // Direction tidak dikenal ditolak validasi.
        $this->as($this->adminToken)->postJson(
            '/api/v1/admin/inventory/transfers',
            $this->transferPayload($product, ['direction' => 'gudang_ke_gudang']),
        )->assertStatus(422);

        // Daftar transfer bisa difilter arah; arah balik tampil.
        $this->as($this->adminToken)->getJson(
            '/api/v1/admin/inventory/transfers?product_id='.$product->id.'&direction=warehouse_to_store'
        )->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.id', $transferId)
            ->assertJsonPath('data.items.0.direction', 'warehouse_to_store');
        $this->as($this->adminToken)->getJson(
            '/api/v1/admin/inventory/transfers?product_id='.$product->id.'&direction=store_to_warehouse'
        )->assertOk()->assertJsonPath('data.pagination.total', 0);
    }

    public function test_pull_back_cannot_exceed_warehouse_available_after_reservation(): void
    {
        // Store 2 + gudang luar 10; order 8 mengalokasikan store 2
        // lalu gudang luar 6, jadi tersedia gudang luar tinggal 4.
        $product = $this->makeProduct('TWA-003', storeQty: 2, externalQty: 10);
        $this->confirmOrder($product, 8);

        // Fisik gudang luar 10 cukup untuk 5, tetapi 6 tereservasi:
        // tarik 5 harus gagal dan stok tidak bergerak.
        $this->as($this->adminToken)->postJson(
            '/api/v1/admin/inventory/transfers',
            $this->transferPayload($product, [
                'quantity_pieces' => 5,
                'direction' => 'warehouse_to_store',
            ]),
        )->assertStatus(422)
            ->assertJsonPath('error.code', 'INSUFFICIENT_AVAILABLE_STOCK')
            ->assertJsonPath('error.details.direction', 'warehouse_to_store')
            ->assertJsonPath('error.details.from_stock_location_id', $this->external->id)
            ->assertJsonPath('error.details.to_stock_location_id', $this->storeLocation->id)
            ->assertJsonPath('error.details.physical_pieces', 10)
            ->assertJsonPath('error.details.reserved_pieces', 6)
            ->assertJsonPath('error.details.available_pieces', 4)
            ->assertJsonPath('error.details.requested_pieces', 5);
        $this->assertSame(2, $this->locationQty($product, $this->storeLocation));
        $this->assertSame(10, $this->locationQty($product, $this->external));
        $this->assertSame(12, (int) $product->fresh()->sellable_stock);

        // Tarik tepat sebesar tersedia boleh; reservasi tetap utuh.
        $this->as($this->adminToken)->postJson(
            '/api/v1/admin/inventory/transfers',
            $this->transferPayload($product, [
                'quantity_pieces' => 4,
                'direction' => 'warehouse_to_store',
            ]),
        )->assertCreated();
        $this->assertSame(6, $this->locationQty($product, $this->storeLocation));
        $this->assertSame(6, $this->locationQty($product, $this->external));
        $this->assertSame(12, (int) $product->fresh()->sellable_stock);
        $this->assertSame(8, (int) $product->fresh()->reserved_stock);
    }

    public function test_store_isolation_for_warehouse_product_and_listing(): void
    {
        $product = $this->makeProduct('TWA-004', storeQty: 5, externalQty: 5);

        $storeB = Store::query()->create(['name' => 'Toko B', 'is_active' => true]);
        $adminB = User::factory()->administrator()->inStore($storeB)
            ->create(['username' => 'admin_toko_b']);
        $adminBToken = $adminB->createToken('admin-b')->plainTextToken;
        // Lokasi store toko B dibuat saat adminnya membuka daftar lokasi.
        $this->as($adminBToken)->getJson('/api/v1/admin/stock-locations')->assertOk();
        $externalB = StockLocation::withoutGlobalScopes()->create([
            'store_id' => $storeB->id,
            'type' => StockLocation::TYPE_EXTERNAL,
            'name' => 'Gudang Toko B',
            'is_active' => true,
        ]);
        $productB = $this->makeProduct('TWA-B01', storeQty: 5, externalQty: 5, store: $storeB, external: $externalB);

        // Gudang luar toko lain tidak bisa ditarik/dituju admin toko ini.
        foreach (['warehouse_to_store', 'store_to_warehouse'] as $direction) {
            $this->as($this->adminToken)->postJson(
                '/api/v1/admin/inventory/transfers',
                $this->transferPayload($product, [
                    'to_stock_location_id' => $externalB->id,
                    'direction' => $direction,
                ]),
            )->assertStatus(422)
                ->assertJsonPath('error.code', 'STOCK_LOCATION_INVALID');
        }

        // Barang toko lain tidak ditemukan dari toko ini.
        $this->as($this->adminToken)->postJson(
            '/api/v1/admin/inventory/transfers',
            $this->transferPayload($productB, ['direction' => 'warehouse_to_store']),
        )->assertStatus(404);

        $this->assertSame(5, $this->locationQty($product, $this->external));
        $this->assertSame(5, $this->locationQty($productB, $externalB));

        // Transfer toko ini tidak bocor ke daftar toko B.
        $this->as($this->adminToken)->postJson(
            '/api/v1/admin/inventory/transfers',
            $this->transferPayload($product, [
                'quantity_pieces' => 2,
                'direction' => 'warehouse_to_store',
            ]),
        )->assertCreated();
        $this->as($adminBToken)->getJson('/api/v1/admin/inventory/transfers')
            ->assertOk()->assertJsonPath('data.pagination.total', 0);
        $this->as($adminBToken)->getJson('/api/v1/admin/inventory/movements?movement_type=transfer')
            ->assertOk()->assertJsonPath('data.pagination.total', 0);
    }

    public function test_movement_history_narrative_both_directions_in_wib(): void
    {
        // 12.01 UTC = 19.01 WIB hari yang sama.
        $this->travelTo(CarbonImmutable::create(2026, 12, 29, 12, 1, 19, 'UTC'));

        $product = $this->makeProduct('TWA-005', storeQty: 15, externalQty: 5);
        $this->as($this->adminToken)->postJson(
            '/api/v1/admin/inventory/transfers',
            $this->transferPayload($product, ['quantity_pieces' => 3]),
        )->assertCreated();
        $this->as($this->adminToken)->postJson(
            '/api/v1/admin/inventory/transfers',
            $this->transferPayload($product, [
                'quantity_pieces' => 2,
                'direction' => 'warehouse_to_store',
            ]),
        )->assertCreated();

        $history = $this->as($this->adminToken)->getJson(
            '/api/v1/admin/inventory/movements?product_id='.$product->id.'&movement_type=transfer'
        )->assertOk()->assertJsonPath('data.pagination.total', 2);
        $events = collect($history->json('data.items'))->keyBy('transfer_direction');

        $forward = $events->get('store_to_warehouse');
        $this->assertNotNull($forward);
        $this->assertSame(
            'Admin Utama memindahkan 3 pcs Barang TWA-005 (TWA-005) '
            .'dari Stock Gudang Store ke Stock Gudang Luar Gudang Belakang. '
            .'Sisa Stock Gudang Store: 12 pcs; '
            .'sisa Stock Gudang Luar Gudang Belakang: 8 pcs. '
            .'29 Desember 2026 pukul 19.01 WIB.',
            $forward['narrative'],
        );
        $this->assertSame(15, $forward['from_balance_before']);
        $this->assertSame(12, $forward['from_balance_after']);
        $this->assertSame(5, $forward['to_balance_before']);
        $this->assertSame(8, $forward['to_balance_after']);
        $this->assertSame(20, $forward['total_before']);
        $this->assertSame(20, $forward['total_after']);

        $back = $events->get('warehouse_to_store');
        $this->assertNotNull($back);
        $this->assertSame(
            'Admin Utama memindahkan 2 pcs Barang TWA-005 (TWA-005) '
            .'dari Stock Gudang Luar Gudang Belakang ke Stock Gudang Store. '
            .'Sisa Stock Gudang Luar Gudang Belakang: 6 pcs; '
            .'sisa Stock Gudang Store: 14 pcs. '
            .'29 Desember 2026 pukul 19.01 WIB.',
            $back['narrative'],
        );
        $this->assertSame($this->external->id, $back['from_stock_location_id']);
        $this->assertSame($this->storeLocation->id, $back['to_stock_location_id']);
        $this->assertSame(8, $back['from_balance_before']);
        $this->assertSame(6, $back['from_balance_after']);
        $this->assertSame(12, $back['to_balance_before']);
        $this->assertSame(14, $back['to_balance_after']);
        $this->assertSame(20, $back['total_after']);
        $this->assertSame($this->admin->id, $back['actor']['id']);

        // Ledger tetap sepasang transfer_out/transfer_in per transfer.
        $movements = StockMovement::withoutGlobalScopes()
            ->where('product_id', $product->id)
            ->whereIn('movement_type', [StockMovement::TYPE_TRANSFER_OUT, StockMovement::TYPE_TRANSFER_IN])
            ->get();
        $this->assertCount(4, $movements);
        $this->assertSame(0, (int) $movements->sum('quantity_delta'));
    }

    public function test_admin_gudang_cannot_bypass_approval_and_cannot_use_admin_transfer(): void
    {
        $product = $this->makeProduct('TWA-006', storeQty: 10, externalQty: 10);
        $adminGudang = User::factory()->adminGudang($this->external->id)->inStore($this->store)
            ->create(['name' => 'Admin Gudang Belakang', 'username' => 'ag_dua_arah']);
        $agToken = $adminGudang->createToken('ag')->plainTextToken;

        // Endpoint transfer admin utama tetap khusus administrator,
        // dua arah sekalipun; sales juga ditolak.
        foreach (['store_to_warehouse', 'warehouse_to_store'] as $direction) {
            $this->as($agToken)->postJson(
                '/api/v1/admin/inventory/transfers',
                $this->transferPayload($product, ['direction' => $direction]),
            )->assertForbidden();
            $this->as($this->salesToken)->postJson(
                '/api/v1/admin/inventory/transfers',
                $this->transferPayload($product, ['direction' => $direction]),
            )->assertForbidden();
        }

        // Bypass lewat endpoint lama ditutup: edit qty turun
        // 10 -> 7 dan hapus baris ber-qty ditolak 422 tanpa
        // menggerakkan stok gudang luar maupun store.
        $this->as($agToken)->patchJson("/api/v1/admin-gudang/products/{$product->id}", [
            'quantity_pieces' => 7,
        ])->assertStatus(422)
            ->assertJsonPath('error.code', 'WAREHOUSE_TRANSFER_APPROVAL_REQUIRED')
            ->assertJsonPath('error.details.requested_pieces', 3);
        $this->as($agToken)->deleteJson("/api/v1/admin-gudang/products/{$product->id}")
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'WAREHOUSE_TRANSFER_APPROVAL_REQUIRED')
            ->assertJsonPath('error.details.requested_pieces', 10);
        $this->assertSame(10, $this->locationQty($product, $this->storeLocation));
        $this->assertSame(10, $this->locationQty($product, $this->external));
        $this->assertSame(20, (int) $product->fresh()->sellable_stock);

        // Edit naik tetap langsung mengambil selisih dari store.
        $this->as($agToken)->patchJson("/api/v1/admin-gudang/products/{$product->id}", [
            'quantity_pieces' => 12,
        ])->assertOk()
            ->assertJsonPath('data.store_quantity_before', 10)
            ->assertJsonPath('data.store_quantity_after', 8);
        $this->assertSame(8, $this->locationQty($product, $this->storeLocation));
        $this->assertSame(12, $this->locationQty($product, $this->external));

        // Jalur sahnya pengajuan selisih 3 + persetujuan admin
        // utama: gudang 12 -> 9, store 8 -> 11, total tetap.
        $request = $this->as($agToken)->postJson('/api/v1/warehouse-transfer-requests', [
            'product_id' => $product->id,
            'quantity_pieces' => 3,
        ])->assertCreated();
        $this->assertSame(8, $this->locationQty($product, $this->storeLocation));
        $this->assertSame(12, $this->locationQty($product, $this->external));
        $this->as($this->adminToken)
            ->postJson('/api/v1/admin/warehouse-transfer-requests/'.$request->json('data.id').'/approve')
            ->assertOk();
        $this->assertSame(11, $this->locationQty($product, $this->storeLocation));
        $this->assertSame(9, $this->locationQty($product, $this->external));
        $this->assertSame(20, (int) $product->fresh()->sellable_stock);

        // Riwayat admin_gudang memuat event persetujuan itu sebagai
        // narasi warehouse_to_store dari gudangnya sendiri.
        $own = $this->as($agToken)->getJson(
            '/api/v1/admin-gudang/stock-movements?movement_type=transfer&product_id='.$product->id
        )->assertOk();
        $event = collect($own->json('data.items'))->firstWhere('transfer_direction', 'warehouse_to_store');
        $this->assertNotNull($event);
        $this->assertStringContainsString(
            'Admin Gudang Belakang mengajukan pindah 3 pcs Barang TWA-006 (TWA-006) '
            .'dari Stock Gudang Luar Gudang Belakang ke Stock Gudang Store; '
            .'Admin Utama menyetujui dan memindahkannya.',
            (string) $event['narrative'],
        );
        $this->assertStringContainsString('WIB.', (string) $event['narrative']);
    }
}
