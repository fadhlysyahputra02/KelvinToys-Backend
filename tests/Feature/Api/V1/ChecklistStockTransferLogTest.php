<?php

namespace Tests\Feature\Api\V1;

use App\Events\WarehouseChecklistChanged;
use App\Models\OrderItemStockAllocation;
use App\Models\Product;
use App\Models\ProductStockLocation;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\Store;
use App\Models\User;
use App\Models\UserAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Stok lokasi hanya berkurang setelah checklist lokasi itu lengkap
 * (idempoten), transfer store -> gudang luar atomik, setiap
 * pergerakan tercatat di riwayat, dan migrasi akun gudang lama
 * menjadi admin_gudang aman dijalankan ulang.
 */
class ChecklistStockTransferLogTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private User $admin;

    private User $sales;

    private string $adminToken;

    private string $salesToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = Store::query()->orderBy('id')->firstOrFail();
        $this->admin = User::factory()->administrator()->inStore($this->store)->create();
        $this->sales = User::factory()->sales()->inStore($this->store)->create();
        $this->adminToken = $this->admin->createToken('admin')->plainTextToken;
        $this->salesToken = $this->sales->createToken('sales')->plainTextToken;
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

    private function storeLocation(): StockLocation
    {
        $response = $this->as($this->adminToken)->getJson('/api/v1/admin/stock-locations')->assertOk();
        $store = collect($response->json('data.items'))->firstWhere('type', 'store');
        $this->assertNotNull($store);

        return StockLocation::query()->findOrFail($store['id']);
    }

    private function makeExternal(string $name, ?Store $store = null, bool $active = true): StockLocation
    {
        return StockLocation::withoutGlobalScopes()->create([
            'store_id' => ($store ?? $this->store)->id,
            'type' => StockLocation::TYPE_EXTERNAL,
            'name' => $name,
            'is_active' => $active,
        ]);
    }

    private function makeProduct(string $code, int $sellable): Product
    {
        $product = new Product;
        $product->forceFill([
            'store_id' => $this->store->id,
            'item_code' => $code,
            'name' => 'Barang '.$code,
            'normalized_name' => Product::normalizeName('Barang '.$code),
            'pieces_per_box' => 12,
            'selling_price_piece' => '10000',
            'selling_price_box' => '110000',
            'latest_cost_piece' => '6000',
            'sellable_stock' => $sellable,
            'reserved_stock' => 0,
            'unsellable_stock' => 0,
            'is_active' => true,
            'version' => 1,
            'inventory_revision' => 1,
            'has_stock_history' => true,
        ])->save();

        return $product;
    }

    /** @param array<int, int> $qtyByLocationId */
    private function setLocationStock(Product $product, array $qtyByLocationId): void
    {
        foreach ($qtyByLocationId as $locationId => $qty) {
            ProductStockLocation::withoutGlobalScopes()->create([
                'store_id' => $product->store_id,
                'product_id' => $product->id,
                'stock_location_id' => $locationId,
                'quantity_pieces' => $qty,
                'reserved_pieces' => 0,
            ]);
        }
    }

    private function locationRow(Product $product, StockLocation $location): ?ProductStockLocation
    {
        return ProductStockLocation::withoutGlobalScopes()
            ->where('product_id', $product->id)
            ->where('stock_location_id', $location->id)
            ->first();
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

    private function adminGudangToken(StockLocation $location, string $username): string
    {
        $user = User::factory()->adminGudang($location->id)->inStore($this->store)
            ->create(['username' => $username]);

        return $user->createToken('ag')->plainTextToken;
    }

    /** Centang semua item satu kelompok lalu complete; kembalikan response complete. */
    private function completeGroup(string $token, int $orderId, int $groupIndex, ?int $locationId = null): mixed
    {
        $detail = $this->as($token)->getJson("/api/v1/checklists/{$orderId}")->assertOk();
        foreach ($detail->json("data.checklist_detail.groups.{$groupIndex}.items") as $item) {
            $this->as($token)->patchJson(
                "/api/v1/checklists/{$orderId}/items/{$item['id']}",
                ['is_checked' => true],
            )->assertOk();
        }

        return $this->as($token)->postJson(
            "/api/v1/checklists/{$orderId}/complete",
            $locationId !== null ? ['stock_location_id' => $locationId] : [],
        );
    }

    public function test_migration_converts_legacy_warehouse_accounts_and_is_resumable(): void
    {
        $first = $this->makeExternal('Gudang Pertama');
        $second = $this->makeExternal('Gudang Kedua');
        $inactive = $this->makeExternal('Gudang Nonaktif', active: false);
        $storeB = Store::query()->create(['name' => 'Toko Tanpa Gudang Luar', 'is_active' => true]);

        $legacy = User::factory()->inStore($this->store)->create([
            'username' => 'gudang_lama', 'role' => 'warehouse',
        ]);
        UserAccess::query()->create(['user_id' => $legacy->id, 'access' => 'warehouse']);

        $salesWarehouse = User::factory()->accesses(['sales'])->inStore($this->store)->create([
            'username' => 'sales_gudang_lama', 'role' => 'sales',
        ]);
        UserAccess::query()->create(['user_id' => $salesWarehouse->id, 'access' => 'warehouse']);

        // Sudah admin_gudang terikat gudang kedua + sisa access warehouse: dedupe, ikatan dipertahankan.
        $bound = User::factory()->adminGudang($second->id)->inStore($this->store)
            ->create(['username' => 'ag_sudah_terikat']);
        UserAccess::query()->create(['user_id' => $bound->id, 'access' => 'warehouse']);

        // Ikatan tidak valid (gudang nonaktif) diarahkan ke gudang aktif pertama.
        $invalidBound = User::factory()->inStore($this->store)->create([
            'username' => 'gudang_nonaktif', 'role' => 'warehouse',
            'stock_location_id' => $inactive->id,
        ]);
        UserAccess::query()->create(['user_id' => $invalidBound->id, 'access' => 'warehouse']);

        // Store tanpa gudang luar aktif: admin_gudang belum terikat.
        $unbound = User::factory()->inStore($storeB)->create([
            'username' => 'gudang_tanpa_luar', 'role' => 'warehouse',
        ]);
        UserAccess::query()->create(['user_id' => $unbound->id, 'access' => 'warehouse']);

        // Administrator tidak disentuh, pivot warehouse-nya dibuang.
        UserAccess::query()->create(['user_id' => $this->admin->id, 'access' => 'warehouse']);

        $migration = require database_path(
            'migrations/2026_12_28_220000_remove_warehouse_role_checklist_stock_deduction.php'
        );
        $migration->up();
        // Resumable: jalan kedua tidak mengubah hasil.
        $migration->up();

        $legacy->refresh();
        $this->assertSame('admin_gudang', $legacy->role);
        $this->assertSame(['admin_gudang'], $legacy->accessList());
        $this->assertSame($first->id, (int) $legacy->stock_location_id);

        $salesWarehouse->refresh();
        $this->assertSame('sales', $salesWarehouse->role);
        $this->assertSame(['sales', 'admin_gudang'], $salesWarehouse->accessList());
        $this->assertSame($first->id, (int) $salesWarehouse->stock_location_id);

        $bound->refresh();
        $this->assertSame(['admin_gudang'], $bound->accessList());
        $this->assertSame($second->id, (int) $bound->stock_location_id);

        $invalidBound->refresh();
        $this->assertSame($first->id, (int) $invalidBound->stock_location_id);

        $unbound->refresh();
        $this->assertSame('admin_gudang', $unbound->role);
        $this->assertNull($unbound->stock_location_id);
        $this->assertTrue($unbound->toApiArray()['admin_gudang_unbound']);
        $this->as($unbound->createToken('ag')->plainTextToken)
            ->getJson('/api/v1/checklists')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'ADMIN_GUDANG_LOCATION_REQUIRED');

        $this->admin->refresh();
        $this->assertSame('administrator', $this->admin->role);
        $this->assertSame([], $this->admin->accessList());
        $this->assertSame(0, UserAccess::query()->where('access', 'warehouse')->count());
    }

    public function test_migration_backfills_consumed_allocations_as_already_deducted(): void
    {
        $storeLocation = $this->storeLocation();
        $product = $this->makeProduct('MIG-001', 10);
        $this->setLocationStock($product, [$storeLocation->id => 10]);
        $orderId = $this->confirmOrder($product, 4);

        // Alokasi cara lama: consumed saat finalize, stok sudah berkurang.
        OrderItemStockAllocation::query()->update([
            'status' => OrderItemStockAllocation::STATUS_CONSUMED,
            'deducted_pieces' => 0,
            'deducted_at' => null,
        ]);

        $migration = require database_path(
            'migrations/2026_12_28_220000_remove_warehouse_role_checklist_stock_deduction.php'
        );
        $migration->up();

        $allocation = OrderItemStockAllocation::query()->firstOrFail();
        $this->assertSame(4, (int) $allocation->deducted_pieces);
        $this->assertNotNull($allocation->deducted_at);
        $this->assertSame($orderId, (int) $allocation->orderItem->order_id);
    }

    public function test_checklist_deduction_timing_per_location_and_idempotent(): void
    {
        $storeLocation = $this->storeLocation();
        $external = $this->makeExternal('Gudang Belakang');
        $agToken = $this->adminGudangToken($external, 'ag_timing');

        $product = $this->makeProduct('DED-001', 20);
        $this->setLocationStock($product, [$storeLocation->id => 8, $external->id => 12]);
        $orderId = $this->confirmOrder($product, 14); // store 8 + luar 6

        // Sebelum checklist: fisik utuh, tersedia berkurang reservasi.
        $this->assertSame(20, (int) $product->fresh()->sellable_stock);
        $this->assertSame(14, (int) $product->fresh()->reserved_stock);
        $payload = $this->as($this->salesToken)
            ->getJson("/api/v1/inventory/products/{$product->id}")->assertOk();
        $this->assertSame(6, $payload->json('data.product.total_available_pieces'));
        $this->assertSame(20, $payload->json('data.product.sellable_stock'));
        $this->assertSame(8, $payload->json('data.product.stock_locations.0.physical_pieces'));
        $this->assertSame(0, $payload->json('data.product.stock_locations.0.available_pieces'));

        // Oversell dicegah reservasi: order baru 7 pcs ditolak.
        $draft = $this->as($this->salesToken)->postJson('/api/v1/orders', [
            'idempotency_key' => $this->key('draft-over'),
            'customer_name' => 'Pelanggan Lain',
            'items' => [['product_id' => $product->id, 'input_quantity' => 7, 'input_unit' => 'pcs']],
        ]);
        if ($draft->status() === 201) {
            $this->as($this->salesToken)->postJson(
                '/api/v1/orders/'.(int) $draft->json('data.order.id').'/confirm',
                ['idempotency_key' => $this->key('confirm-over'), 'version' => 1],
            )->assertStatus(422);
        }

        // Complete gudang luar saja: hanya lokasi itu berkurang.
        $this->completeGroup($agToken, $orderId, 0)->assertOk()
            ->assertJsonPath('data.stock_deduction.deducted_pieces', 6)
            ->assertJsonPath('data.stock_deduction.already_deducted', false);
        $this->assertSame(6, (int) $this->locationRow($product, $external)->quantity_pieces);
        $this->assertSame(0, (int) $this->locationRow($product, $external)->reserved_pieces);
        $this->assertSame(8, (int) $this->locationRow($product, $storeLocation)->quantity_pieces);
        $this->assertSame(8, (int) $this->locationRow($product, $storeLocation)->reserved_pieces);
        $this->assertSame(14, (int) $product->fresh()->sellable_stock);

        // Complete ulang idempoten: tidak mengurangi lagi.
        $this->as($agToken)->postJson("/api/v1/checklists/{$orderId}/complete")->assertOk()
            ->assertJsonPath('data.stock_deduction.deducted_pieces', 0)
            ->assertJsonPath('data.stock_deduction.already_deducted', true);
        $this->assertSame(6, (int) $this->locationRow($product, $external)->quantity_pieces);

        // Reopen tidak mengembalikan stok; complete lagi tetap sekali.
        $this->as($agToken)->postJson("/api/v1/checklists/{$orderId}/reopen")->assertOk();
        $this->assertSame(6, (int) $this->locationRow($product, $external)->quantity_pieces);
        $this->as($agToken)->postJson("/api/v1/checklists/{$orderId}/complete")->assertOk()
            ->assertJsonPath('data.stock_deduction.deducted_pieces', 0);
        $this->assertSame(6, (int) $this->locationRow($product, $external)->quantity_pieces);

        // Admin utama menyelesaikan store: total berkurang 14 tepat sekali.
        $this->completeGroup($this->adminToken, $orderId, 0, $storeLocation->id)->assertOk()
            ->assertJsonPath('data.stock_deduction.deducted_pieces', 8);
        $this->assertSame(0, (int) $this->locationRow($product, $storeLocation)->quantity_pieces);
        $this->assertSame(6, (int) $product->fresh()->sellable_stock);
        $this->assertSame(0, (int) $product->fresh()->reserved_stock);

        $deductions = StockMovement::query()
            ->where('movement_type', StockMovement::TYPE_CHECKLIST_DEDUCTION)
            ->where('product_id', $product->id)->get();
        $this->assertSame(2, $deductions->count());
        $this->assertSame(-14, (int) $deductions->sum('quantity_delta'));
    }

    public function test_cancel_before_complete_releases_reservation_cancel_after_restocks(): void
    {
        $storeLocation = $this->storeLocation();
        $product = $this->makeProduct('CAN-001', 10);
        $this->setLocationStock($product, [$storeLocation->id => 10]);

        // Cancel sebelum checklist lengkap: fisik tidak berubah.
        $orderId = $this->confirmOrder($product, 4);
        $this->as($this->adminToken)->postJson("/api/v1/admin/orders/{$orderId}/cancel", [
            'idempotency_key' => $this->key('cancel'),
            'version' => 2,
            'reason' => 'Batal uji',
        ])->assertOk();
        $this->assertSame(10, (int) $this->locationRow($product, $storeLocation)->quantity_pieces);
        $this->assertSame(0, (int) $product->fresh()->reserved_stock);
        $this->assertSame(1, StockMovement::query()
            ->where('movement_type', StockMovement::TYPE_RESERVATION_RELEASED)
            ->where('product_id', $product->id)->count());

        // Cancel setelah checklist lengkap: bagian terkurangi di-restock.
        $orderId2 = $this->confirmOrder($product, 4);
        $this->completeGroup($this->adminToken, $orderId2, 0)->assertOk();
        $this->assertSame(6, (int) $this->locationRow($product, $storeLocation)->quantity_pieces);
        $this->as($this->adminToken)->postJson("/api/v1/admin/orders/{$orderId2}/cancel", [
            'idempotency_key' => $this->key('cancel2'),
            'version' => 2,
            'reason' => 'Batal setelah checklist',
        ])->assertOk();
        $this->assertSame(10, (int) $this->locationRow($product, $storeLocation)->quantity_pieces);
        $this->assertSame(10, (int) $product->fresh()->sellable_stock);
        $this->assertSame(1, StockMovement::query()
            ->where('movement_type', StockMovement::TYPE_CANCEL_RESTOCK)
            ->where('product_id', $product->id)->count());
    }

    public function test_transfer_store_to_external_atomic_idempotent_and_guarded(): void
    {
        $storeLocation = $this->storeLocation();
        $external = $this->makeExternal('Gudang Belakang');
        $inactive = $this->makeExternal('Gudang Nonaktif', active: false);
        $agToken = $this->adminGudangToken($external, 'ag_transfer');

        $product = $this->makeProduct('TRF-001', 20);
        $this->setLocationStock($product, [$storeLocation->id => 15, $external->id => 5]);

        // Reservasi 10 dari store: tersedia store tinggal 5.
        $this->confirmOrder($product, 10);

        $payload = [
            'product_id' => $product->id,
            'to_stock_location_id' => $external->id,
            'quantity_pieces' => 6,
            'reason' => 'Pindah stok',
            'idempotency_key' => $this->key('transfer'),
        ];
        $this->as($this->adminToken)->postJson('/api/v1/admin/inventory/transfers', $payload)
            ->assertStatus(422); // melebihi tersedia

        $payload['quantity_pieces'] = 5;
        $created = $this->as($this->adminToken)
            ->postJson('/api/v1/admin/inventory/transfers', $payload)
            ->assertCreated()
            ->assertJsonPath('data.transfer.quantity_pieces', 5)
            ->assertJsonPath('data.transfer.reason', 'Pindah stok')
            ->assertJsonPath('data.idempotent_replay', false);
        $transferId = (int) $created->json('data.transfer.id');

        $this->assertSame(10, (int) $this->locationRow($product, $storeLocation)->quantity_pieces);
        $this->assertSame(10, (int) $this->locationRow($product, $external)->quantity_pieces);
        $this->assertSame(20, (int) $product->fresh()->sellable_stock);

        // Replay key sama: transfer yang sama, stok tidak bergerak lagi.
        $this->as($this->adminToken)->postJson('/api/v1/admin/inventory/transfers', $payload)
            ->assertOk()
            ->assertJsonPath('data.transfer.id', $transferId)
            ->assertJsonPath('data.idempotent_replay', true);
        $this->assertSame(10, (int) $this->locationRow($product, $external)->quantity_pieces);

        // Key sama payload beda: konflik.
        $conflict = $payload;
        $conflict['quantity_pieces'] = 4;
        $this->as($this->adminToken)->postJson('/api/v1/admin/inventory/transfers', $conflict)
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');

        // Tujuan tidak valid: lokasi store / nonaktif / tanpa alasan.
        foreach ([
            ['to_stock_location_id' => $storeLocation->id],
            ['to_stock_location_id' => $inactive->id],
            ['reason' => ''],
            ['quantity_pieces' => 0],
        ] as $override) {
            $this->as($this->adminToken)->postJson('/api/v1/admin/inventory/transfers', array_merge([
                'product_id' => $product->id,
                'to_stock_location_id' => $external->id,
                'quantity_pieces' => 1,
                'reason' => 'Uji',
            ], $override))->assertStatus(422);
        }

        // Admin_gudang/sales tidak boleh transfer.
        $this->as($agToken)->postJson('/api/v1/admin/inventory/transfers', $payload)->assertForbidden();
        $this->as($this->salesToken)->postJson('/api/v1/admin/inventory/transfers', $payload)->assertForbidden();

        // Daftar transfer + movement pair.
        $this->as($this->adminToken)
            ->getJson('/api/v1/admin/inventory/transfers?product_id='.$product->id)
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.id', $transferId);
        $movements = StockMovement::query()
            ->whereIn('movement_type', [StockMovement::TYPE_TRANSFER_OUT, StockMovement::TYPE_TRANSFER_IN])
            ->where('product_id', $product->id)->get();
        $this->assertSame(2, $movements->count());
        $this->assertSame(-5, (int) $movements->firstWhere('movement_type', 'transfer_out')->quantity_delta);
        $this->assertSame(5, (int) $movements->firstWhere('movement_type', 'transfer_in')->quantity_delta);
    }

    public function test_movement_history_filters_and_admin_gudang_scope(): void
    {
        $storeLocation = $this->storeLocation();
        $external = $this->makeExternal('Gudang Belakang');
        $other = $this->makeExternal('Gudang Lain');
        $agToken = $this->adminGudangToken($external, 'ag_log');

        $product = $this->makeProduct('LOG-001', 20);
        $this->setLocationStock($product, [$storeLocation->id => 15, $external->id => 5]);

        $this->as($this->adminToken)->postJson('/api/v1/admin/inventory/transfers', [
            'product_id' => $product->id,
            'to_stock_location_id' => $external->id,
            'quantity_pieces' => 3,
            'reason' => 'Isi gudang luar',
        ])->assertCreated();

        // Admin_gudang edit qty gudangnya naik 8 -> 10: selisih 2
        // pindahan dari store, tercatat transfer juga (total tetap).
        $this->as($agToken)->patchJson("/api/v1/admin-gudang/products/{$product->id}", [
            'quantity_pieces' => 10,
        ])->assertOk()
            ->assertJsonPath('data.store_quantity_before', 12)
            ->assertJsonPath('data.store_quantity_after', 10);
        $this->assertSame(20, (int) $product->fresh()->sellable_stock);

        // Admin utama filter lokasi + item.
        $history = $this->as($this->adminToken)->getJson(
            '/api/v1/admin/inventory/movements?product_id='.$product->id
            .'&stock_location_id='.$external->id
        )->assertOk();
        $types = collect($history->json('data.items'))->pluck('movement_type')->all();
        $this->assertContains('transfer', $types);
        $this->assertNotContains('transfer_in', $types);
        $this->assertNotContains('transfer_out', $types);
        // Dua event transfer gabungan (bukan pasangan baris in/out):
        // transfer admin utama gudang luar 5 -> 8 dan edit qty
        // admin_gudang 8 -> 10, keduanya dari store ber-referensi
        // stock_transfer dengan aktor masing-masing. Filter lokasi
        // gudang luar membaca saldo sisi tujuan.
        $transfers = collect($history->json('data.items'))
            ->where('movement_type', 'transfer')
            ->sortBy('to_balance_before')
            ->values();
        $this->assertCount(2, $transfers);
        $transfer = $transfers[0];
        $this->assertSame('Transfer stok', $transfer['label']);
        $this->assertSame(3, $transfer['quantity']);
        $this->assertSame('in', $transfer['direction']);
        $this->assertSame($storeLocation->id, $transfer['from_stock_location_id']);
        $this->assertSame($external->id, $transfer['to_stock_location_id']);
        $this->assertSame('store', $transfer['from_location']['type']);
        $this->assertSame('external', $transfer['to_location']['type']);
        $this->assertSame(15, $transfer['from_balance_before']);
        $this->assertSame(12, $transfer['from_balance_after']);
        $this->assertSame(5, $transfer['to_balance_before']);
        $this->assertSame(8, $transfer['to_balance_after']);
        $this->assertSame(5, $transfer['location_balance_before']);
        $this->assertSame(8, $transfer['location_balance_after']);
        $this->assertSame(20, $transfer['total_before']);
        $this->assertSame(20, $transfer['total_after']);
        $this->assertSame($this->admin->id, $transfer['actor']['id']);
        $this->assertNotNull($transfer['occurred_at']);
        $this->assertNotNull($transfer['created_at']);
        $this->assertSame('stock_transfer', $transfer['reference_type']);
        $this->assertSame(8, $transfers[1]['to_balance_before']);
        $this->assertSame(10, $transfers[1]['to_balance_after']);
        $this->assertNotSame($this->admin->id, $transfers[1]['actor']['id']);

        // Filter tipe lama/baru: event transfer gabungan kedua transfer.
        foreach (['transfer', 'transfer_out', 'transfer_in'] as $type) {
            $this->as($this->adminToken)->getJson(
                '/api/v1/admin/inventory/movements?movement_type='.$type.'&product_id='.$product->id
            )->assertOk()->assertJsonPath('data.pagination.total', 2);
        }

        // Admin_gudang hanya gudangnya; filter lokasi lain diabaikan/dipaksa.
        $own = $this->as($agToken)->getJson(
            '/api/v1/admin-gudang/stock-movements?stock_location_id='.$other->id
        )->assertOk();
        foreach ($own->json('data.items') as $item) {
            $this->assertTrue(
                $item['stock_location_id'] === $external->id
                || $item['from_stock_location_id'] === $external->id
                || $item['to_stock_location_id'] === $external->id,
                'Movement di luar gudang admin_gudang bocor.',
            );
        }
        $ownTypes = collect($own->json('data.items'))->pluck('movement_type')->all();
        $this->assertContains('transfer', $ownTypes);
        // Event transfer gabungan yang tujuannya gudang ini tampil
        // satu kali dengan konteks asal barang; movement lokasi lain
        // tidak bocor (dicek loop di atas).

        // Sales ditolak; admin_gudang belum terikat 403.
        $this->as($this->salesToken)->getJson('/api/v1/admin/inventory/movements')->assertForbidden();
        $unbound = User::factory()->adminGudang()->inStore($this->store)->create(['username' => 'ag_belum_terikat']);
        $this->as($unbound->createToken('ag')->plainTextToken)
            ->getJson('/api/v1/admin-gudang/stock-movements')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'ADMIN_GUDANG_LOCATION_REQUIRED');
    }

    public function test_admin_gudang_checklist_change_broadcasts_to_store_channel(): void
    {
        Event::fake([WarehouseChecklistChanged::class]);

        $storeLocation = $this->storeLocation();
        $external = $this->makeExternal('Gudang Belakang');
        $agToken = $this->adminGudangToken($external, 'ag_broadcast');

        $product = $this->makeProduct('BRC-001', 10);
        $this->setLocationStock($product, [$storeLocation->id => 5, $external->id => 5]);
        $orderId = $this->confirmOrder($product, 8);

        $this->completeGroup($agToken, $orderId, 0)->assertOk();

        Event::assertDispatched(WarehouseChecklistChanged::class, function ($event) use ($orderId, $external) {
            $channels = collect($event->broadcastOn())->map(fn ($c) => $c->name)->all();
            $payload = $event->broadcastWith();

            return $event->broadcastAs() === 'warehouse_checklist.changed'
                && in_array('private-store.'.$this->store->id.'.checklists.updates', $channels, true)
                && in_array('private-store.'.$this->store->id.'.checklists.order.'.$orderId, $channels, true)
                && $payload['order_id'] === $orderId
                && $payload['checklist']['location']['id'] === $external->id
                && $payload['checklist']['status'] === 'completed'
                && $payload['checklist']['stock_deducted'] === true
                && ! array_key_exists('can_mutate', $payload['checklist']);
        });
    }
}
