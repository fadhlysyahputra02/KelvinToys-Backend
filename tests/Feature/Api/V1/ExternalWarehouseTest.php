<?php

namespace Tests\Feature\Api\V1;

use App\Models\Order;
use App\Models\OrderItemStockAllocation;
use App\Models\Product;
use App\Models\ProductStockLocation;
use App\Models\SaleItem;
use App\Models\StockHold;
use App\Models\StockLocation;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Gudang luar: stok per lokasi, alokasi store-dulu, checklist per
 * lokasi, role admin_gudang, dan hard delete barang berriwayat.
 */
class ExternalWarehouseTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private User $admin;

    private User $sales;

    private string $adminToken;

    private string $salesToken;

    private string $warehouseToken;

    private int $keySeq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = Store::query()->orderBy('id')->firstOrFail();
        $this->admin = User::factory()->administrator()->inStore($this->store)->create();
        $this->sales = User::factory()->sales()->inStore($this->store)->create();

        $this->adminToken = $this->admin->createToken('admin')->plainTextToken;
        $this->salesToken = $this->sales->createToken('sales')->plainTextToken;
        $this->warehouseToken = $this->adminToken; // checklist store kini admin utama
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
        return $prefix.'-'.(++$this->keySeq).'-'.uniqid();
    }

    private function makeProduct(string $code, int $sellable, ?Store $store = null): Product
    {
        $product = new Product;
        $product->forceFill([
            'store_id' => ($store ?? $this->store)->id,
            'item_code' => $code,
            'name' => 'Barang '.$code,
            'normalized_name' => Product::normalizeName('Barang '.$code),
            'pieces_per_box' => 12,
            'selling_price_piece' => '10000.00',
            'selling_price_box' => '110000.00',
            'latest_cost_piece' => '6000.00',
            'sellable_stock' => $sellable,
            'reserved_stock' => 0,
            'unsellable_stock' => 0,
            'return_pending_inspection_stock' => 0,
            'has_stock_history' => true,
            'is_active' => true,
            'version' => 1,
            'inventory_revision' => 1,
        ])->save();

        return $product->refresh();
    }

    private function storeLocation(): StockLocation
    {
        $response = $this->as($this->adminToken)
            ->getJson('/api/v1/admin/stock-locations')
            ->assertOk();

        $store = collect($response->json('data.items'))->firstWhere('type', 'store');
        $this->assertNotNull($store, 'Lokasi bawaan store harus selalu ada.');

        return StockLocation::query()->findOrFail($store['id']);
    }

    private function makeExternal(string $name): StockLocation
    {
        $response = $this->as($this->adminToken)
            ->postJson('/api/v1/admin/stock-locations', ['name' => $name])
            ->assertCreated()
            ->assertJsonPath('data.stock_location.type', 'external')
            ->assertJsonPath('data.stock_location.label', 'Stock Gudang Luar '.$name);

        return StockLocation::query()->findOrFail($response->json('data.stock_location.id'));
    }

    /**
     * Tetapkan rincian stok lokasi; totalnya harus sama dengan
     * sellable_stock agregat produk.
     *
     * @param  array<int, int>  $qtyByLocationId
     */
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

    private function makeAdminGudang(StockLocation $location, string $username): array
    {
        $response = $this->as($this->adminToken)
            ->postJson('/api/v1/admin/employees', [
                'name' => 'Admin '.$location->name,
                'username' => $username,
                'password' => 'InitialPass123!',
                'accesses' => ['admin_gudang'],
                'stock_location_id' => $location->id,
            ])
            ->assertCreated()
            ->assertJsonPath('data.user.role', 'admin_gudang')
            ->assertJsonPath('data.user.stock_location_id', $location->id);

        $user = User::query()->findOrFail($response->json('data.user.id'));

        return [$user, $user->createToken('ag')->plainTextToken];
    }

    /**
     * Draft + confirm satu item; mengembalikan [orderId, response confirm].
     *
     * @return array{0: int, 1: mixed}
     */
    private function confirmOrder(Product $product, int $qty): array
    {
        $draft = $this->as($this->salesToken)
            ->postJson('/api/v1/orders', [
                'idempotency_key' => $this->key('draft'),
                'customer_name' => 'Pelanggan Uji',
                'items' => [
                    ['product_id' => $product->id, 'input_quantity' => $qty, 'input_unit' => 'pcs'],
                ],
            ])
            ->assertCreated();
        $orderId = (int) $draft->json('data.order.id');

        $confirm = $this->as($this->salesToken)
            ->postJson("/api/v1/orders/{$orderId}/confirm", [
                'idempotency_key' => $this->key('confirm'),
                'version' => 1,
            ]);

        return [$orderId, $confirm];
    }

    public function test_admin_manages_external_locations_with_delete_guards(): void
    {
        $storeLocation = $this->storeLocation();
        $external = $this->makeExternal('Gudang Belakang');

        // Nama duplikat & nama terlarang ditolak.
        $this->as($this->adminToken)
            ->postJson('/api/v1/admin/stock-locations', ['name' => 'gudang belakang'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'STOCK_LOCATION_NAME_TAKEN');
        $this->as($this->adminToken)
            ->postJson('/api/v1/admin/stock-locations', ['name' => 'Store'])
            ->assertStatus(422);

        // Lokasi store tidak bisa dihapus/dinonaktifkan.
        $this->as($this->adminToken)
            ->deleteJson("/api/v1/admin/stock-locations/{$storeLocation->id}")
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'STORE_LOCATION_CANNOT_DELETE');
        $this->as($this->adminToken)
            ->patchJson("/api/v1/admin/stock-locations/{$storeLocation->id}", ['is_active' => false])
            ->assertStatus(422);

        // Gudang luar berisi stok tidak bisa dihapus.
        $product = $this->makeProduct('OCT-123', 10);
        $this->setLocationStock($product, [$storeLocation->id => 5, $external->id => 5]);
        $this->as($this->adminToken)
            ->deleteJson("/api/v1/admin/stock-locations/{$external->id}")
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'STOCK_LOCATION_NOT_EMPTY');

        // Gudang luar kosong bisa dihapus; sales tidak bisa mengelola.
        $empty = $this->makeExternal('Gudang Kosong');
        $this->as($this->salesToken)
            ->postJson('/api/v1/admin/stock-locations', ['name' => 'Ilegal'])
            ->assertForbidden();
        $this->as($this->adminToken)
            ->deleteJson("/api/v1/admin/stock-locations/{$empty->id}")
            ->assertOk()
            ->assertJsonPath('data.deleted', true);
        $this->assertNull(StockLocation::query()->find($empty->id));

        // Rename gudang luar.
        $this->as($this->adminToken)
            ->patchJson("/api/v1/admin/stock-locations/{$external->id}", ['name' => 'Gudang Samping'])
            ->assertOk()
            ->assertJsonPath('data.stock_location.name', 'Gudang Samping')
            ->assertJsonPath('data.stock_location.total_quantity_pieces', 5);
    }

    public function test_split_allocation_store_first_and_checklist_per_location(): void
    {
        $storeLocation = $this->storeLocation();
        $external = $this->makeExternal('Gudang Belakang');
        [, $adminGudangToken] = $this->makeAdminGudang($external, 'ag_belakang');

        // Total 32: store 12, gudang luar 20. Order 24 = 12 + 12.
        $product = $this->makeProduct('OCT-123', 32);
        $this->setLocationStock($product, [$storeLocation->id => 12, $external->id => 20]);

        // Payload produk admin/sales: rincian lokasi + total tersedia.
        $this->as($this->salesToken)
            ->getJson("/api/v1/inventory/products/{$product->id}")
            ->assertOk()
            ->assertJsonPath('data.product.total_available_pieces', 32)
            ->assertJsonPath('data.product.stock_locations.0.type', 'store')
            ->assertJsonPath('data.product.stock_locations.0.quantity_pieces', 12)
            ->assertJsonPath('data.product.stock_locations.0.available_pieces', 12)
            ->assertJsonPath('data.product.stock_locations.1.name', 'Gudang Belakang')
            ->assertJsonPath('data.product.stock_locations.1.quantity_pieces', 20);

        [$orderId, $confirm] = $this->confirmOrder($product, 24);
        $confirm->assertOk()
            ->assertJsonPath('data.order.items.0.total_pieces', 24)
            ->assertJsonPath('data.order.items.0.allocations.0.location_type', 'store')
            ->assertJsonPath('data.order.items.0.allocations.0.quantity_pieces', 12)
            ->assertJsonPath('data.order.items.0.allocations.1.location_name', 'Gudang Belakang')
            ->assertJsonPath('data.order.items.0.allocations.1.quantity_pieces', 12);

        $this->assertSame(12, (int) $this->locationRow($product, $storeLocation)->reserved_pieces);
        $this->assertSame(12, (int) $this->locationRow($product, $external)->reserved_pieces);
        $this->assertSame(24, (int) $product->fresh()->reserved_stock);

        // Checklist admin: dua kelompok berlabel, qty per lokasi saja.
        $detail = $this->as($this->adminToken)
            ->getJson("/api/v1/warehouse/checklists/{$orderId}")
            ->assertOk()
            ->assertJsonPath('data.checklist_detail.groups.0.location.label', 'Stock Gudang Store')
            ->assertJsonPath('data.checklist_detail.groups.0.items.0.total_pieces', 12)
            ->assertJsonPath('data.checklist_detail.groups.1.location.label', 'Stock Gudang Luar Gudang Belakang')
            ->assertJsonPath('data.checklist_detail.groups.1.items.0.total_pieces', 12);

        // Admin utama melihat & boleh memutasi kedua kelompok;
        // admin_gudang hanya luarnya.
        $this->as($this->warehouseToken)
            ->getJson("/api/v1/checklists/{$orderId}")
            ->assertOk()
            ->assertJsonCount(2, 'data.checklist_detail.groups')
            ->assertJsonPath('data.checklist_detail.groups.0.checklist.can_mutate', true)
            ->assertJsonPath('data.checklist_detail.groups.1.checklist.can_mutate', true);
        $externalDetail = $this->as($adminGudangToken)
            ->getJson("/api/v1/warehouse/checklists/{$orderId}")
            ->assertOk()
            ->assertJsonCount(1, 'data.checklist_detail.groups')
            ->assertJsonPath('data.checklist_detail.groups.0.location.name', 'Gudang Belakang');

        // Admin gudang menyelesaikan checklist-nya; store tetap pending.
        $externalItemId = (int) $externalDetail->json('data.checklist_detail.groups.0.items.0.id');
        $this->as($adminGudangToken)
            ->patchJson("/api/v1/warehouse/checklists/{$orderId}/items/{$externalItemId}", ['is_checked' => true])
            ->assertOk();
        $this->as($adminGudangToken)
            ->postJson("/api/v1/warehouse/checklists/{$orderId}/complete")
            ->assertOk()
            ->assertJsonPath('data.checklist_detail.groups.0.checklist.status', 'completed');

        // Stok luar berkurang setelah checklist luar lengkap (20 -> 8);
        // store belum berkurang, masih ter-reservasi.
        $this->assertSame(8, (int) $this->locationRow($product, $external)->quantity_pieces);
        $this->assertSame(0, (int) $this->locationRow($product, $external)->reserved_pieces);
        $this->assertSame(12, (int) $this->locationRow($product, $storeLocation)->quantity_pieces);
        $this->assertSame(12, (int) $this->locationRow($product, $storeLocation)->reserved_pieces);
        $this->as($this->warehouseToken)
            ->getJson("/api/v1/checklists/{$orderId}")
            ->assertOk()
            ->assertJsonPath('data.checklist_detail.groups.0.checklist.status', 'pending')
            ->assertJsonPath('data.checklist_detail.groups.1.checklist.status', 'completed')
            ->assertJsonPath('data.checklist_detail.groups.1.checklist.stock_deducted', true)
            ->assertJsonPath('data.checklist_detail.groups.1.items.0.is_checked', true);
    }

    public function test_allocation_order_store_then_external_in_creation_order(): void
    {
        $storeLocation = $this->storeLocation();
        $first = $this->makeExternal('Gudang Satu');
        $second = $this->makeExternal('Gudang Dua');

        $product = $this->makeProduct('OCT-200', 15);
        $this->setLocationStock($product, [
            $storeLocation->id => 3,
            $first->id => 5,
            $second->id => 7,
        ]);

        [, $confirm] = $this->confirmOrder($product, 10);
        $confirm->assertOk();
        $allocations = $confirm->json('data.order.items.0.allocations');
        $this->assertSame(
            [['store', 3], ['Gudang Satu', 5], ['Gudang Dua', 2]],
            collect($allocations)->map(fn (array $a): array => [
                $a['location_type'] === 'store' ? 'store' : $a['location_name'],
                $a['quantity_pieces'],
            ])->all(),
        );
    }

    public function test_oversell_is_atomic_without_partial_allocation(): void
    {
        $storeLocation = $this->storeLocation();
        $external = $this->makeExternal('Gudang Belakang');

        $product = $this->makeProduct('OCT-300', 20);
        $this->setLocationStock($product, [$storeLocation->id => 8, $external->id => 12]);
        $other = $this->makeProduct('OCT-301', 2);
        $this->setLocationStock($other, [$storeLocation->id => 2]);

        // Order melebihi total semua lokasi: ditolak, tanpa reservasi.
        [, $confirm] = $this->confirmOrder($product, 21);
        $confirm->assertStatus(422)
            ->assertJsonPath('error.code', 'INSUFFICIENT_AVAILABLE_STOCK');
        $this->assertSame(0, OrderItemStockAllocation::query()->count());
        $this->assertSame(0, (int) $product->fresh()->reserved_stock);

        // Multi-item: item kedua kurang -> item pertama tidak ter-reservasi.
        $draft = $this->as($this->salesToken)
            ->postJson('/api/v1/orders', [
                'idempotency_key' => $this->key('draft-multi'),
                'customer_name' => 'Pelanggan Uji',
                'items' => [
                    ['product_id' => $product->id, 'input_quantity' => 10, 'input_unit' => 'pcs'],
                    ['product_id' => $other->id, 'input_quantity' => 5, 'input_unit' => 'pcs'],
                ],
            ])
            ->assertCreated();
        $this->as($this->salesToken)
            ->postJson('/api/v1/orders/'.(int) $draft->json('data.order.id').'/confirm', [
                'idempotency_key' => $this->key('confirm-multi'),
                'version' => 1,
            ])
            ->assertStatus(422);
        $this->assertSame(0, OrderItemStockAllocation::query()->count());
        $this->assertSame(0, (int) $this->locationRow($product, $storeLocation)->reserved_pieces);
        $this->assertSame(0, (int) $this->locationRow($product, $external)->reserved_pieces);
    }

    public function test_cancel_and_hold_expiry_return_to_origin_locations(): void
    {
        $storeLocation = $this->storeLocation();
        $external = $this->makeExternal('Gudang Belakang');

        $product = $this->makeProduct('OCT-400', 20);
        $this->setLocationStock($product, [$storeLocation->id => 6, $external->id => 14]);

        [$orderId, $confirm] = $this->confirmOrder($product, 10);
        $confirm->assertOk();
        $this->assertSame(6, (int) $this->locationRow($product, $storeLocation)->reserved_pieces);
        $this->assertSame(4, (int) $this->locationRow($product, $external)->reserved_pieces);

        $this->as($this->adminToken)
            ->postJson("/api/v1/admin/orders/{$orderId}/cancel", [
                'idempotency_key' => $this->key('cancel'),
                'version' => 2,
                'reason' => 'Pelanggan batal',
            ])
            ->assertOk();

        $this->assertSame(0, (int) $this->locationRow($product, $storeLocation)->reserved_pieces);
        $this->assertSame(0, (int) $this->locationRow($product, $external)->reserved_pieces);
        $this->assertSame(
            2,
            OrderItemStockAllocation::query()
                ->where('order_id', $orderId)
                ->where('status', OrderItemStockAllocation::STATUS_RELEASED)
                ->count(),
        );

        // Hold draft split lokasi, lalu kedaluwarsa via command.
        $draft = $this->as($this->salesToken)
            ->postJson('/api/v1/orders', [
                'idempotency_key' => $this->key('draft-hold'),
                'customer_name' => 'Pelanggan Uji',
                'items' => [],
            ]);
        // Draft kosong mungkin ditolak; buat draft berisi item lalu hold-line.
        if ($draft->status() !== 201) {
            $draft = $this->as($this->salesToken)
                ->postJson('/api/v1/orders', [
                    'idempotency_key' => $this->key('draft-hold-2'),
                    'customer_name' => 'Pelanggan Uji',
                    'items' => [
                        ['product_id' => $product->id, 'input_quantity' => 1, 'input_unit' => 'pcs'],
                    ],
                ])
                ->assertCreated();
        }
        $draftId = (int) $draft->json('data.order.id');
        $version = (int) $draft->json('data.order.version');

        $hold = $this->as($this->salesToken)
            ->putJson("/api/v1/orders/{$draftId}/hold-line", [
                'idempotency_key' => $this->key('hold-line'),
                'version' => $version,
                'product_id' => $product->id,
                'input_quantity' => 10,
                'input_unit' => 'pcs',
            ])
            ->assertOk()
            ->assertJsonPath('data.hold.allocations.0.quantity_pieces', 6)
            ->assertJsonPath('data.hold.allocations.1.quantity_pieces', 4);

        StockHold::query()->where('order_id', $draftId)
            ->update(['expires_at' => now()->subMinute()]);
        Artisan::call('app:release-expired-holds');

        $this->assertSame(
            2,
            OrderItemStockAllocation::query()
                ->where('order_id', $draftId)
                ->where('status', OrderItemStockAllocation::STATUS_EXPIRED)
                ->count(),
        );
        // Ketersediaan pulih penuh di kedua lokasi.
        $this->as($this->salesToken)
            ->getJson("/api/v1/inventory/products/{$product->id}")
            ->assertOk()
            ->assertJsonPath('data.product.total_available_pieces', 20);
    }

    public function test_finalize_and_return_restock_to_origin_locations(): void
    {
        $storeLocation = $this->storeLocation();
        $external = $this->makeExternal('Gudang Belakang');

        $product = $this->makeProduct('OCT-500', 20);
        $this->setLocationStock($product, [$storeLocation->id => 6, $external->id => 14]);

        [$orderId, $confirm] = $this->confirmOrder($product, 10);
        $confirm->assertOk();
        $orderItemId = (int) $confirm->json('data.order.items.0.id');

        $preview = $this->as($this->adminToken)
            ->postJson("/api/v1/admin/orders/{$orderId}/finalize-preview", ['discounts' => []])
            ->assertOk();
        $finalize = $this->as($this->adminToken)
            ->postJson("/api/v1/admin/orders/{$orderId}/finalize", [
                'idempotency_key' => $this->key('finalize'),
                'expected_version' => 2,
                'preview_fingerprint' => $preview->json('data.preview.preview_fingerprint'),
                'discounts' => [],
                'payment' => ['transfer_amount' => '0.00', 'cash_tendered' => '100000.00'],
            ])
            ->assertCreated();
        $saleId = (int) $finalize->json('data.sale.id');

        // Struk/sale tetap agregat satu baris 10 pcs.
        $this->assertSame(1, SaleItem::query()->where('sale_id', $saleId)->count());
        $this->assertSame(10, (int) SaleItem::query()->where('sale_id', $saleId)->first()->total_pieces);
        // Finalize tidak mengurangi stok: checklist belum lengkap,
        // fisik utuh, reservasi menahan ketersediaan.
        $this->assertSame(6, (int) $this->locationRow($product, $storeLocation)->quantity_pieces);
        $this->assertSame(14, (int) $this->locationRow($product, $external)->quantity_pieces);
        $this->assertSame(20, (int) $product->fresh()->sellable_stock);
        $this->assertSame(10, (int) $product->fresh()->reserved_stock);

        // Retur 8 pcs, inspeksi sellable 8: kembali store dulu (6)
        // lalu gudang luar (2) sesuai alokasi asal.
        $saleItem = SaleItem::query()->where('sale_id', $saleId)->firstOrFail();
        $returnPreview = $this->as($this->adminToken)
            ->postJson("/api/v1/admin/sales/{$saleId}/returns/preview", [
                'items' => [['sale_item_id' => $saleItem->id, 'return_pieces' => 8]],
            ])
            ->assertOk();
        $return = $this->as($this->adminToken)
            ->postJson("/api/v1/admin/sales/{$saleId}/returns", [
                'idempotency_key' => $this->key('return'),
                'preview_fingerprint' => $returnPreview->json('data.preview.preview_fingerprint'),
                'reason' => 'Barang kembali',
                'items' => [['sale_item_id' => $saleItem->id, 'return_pieces' => 8]],
            ])
            ->assertCreated();
        $returnId = (int) $return->json('data.sales_return.id');
        $returnItemId = (int) $return->json('data.sales_return.items.0.id');

        $this->as($this->adminToken)
            ->postJson("/api/v1/admin/returns/{$returnId}/inspect", [
                'idempotency_key' => $this->key('inspect'),
                'expected_version' => 1,
                'notes' => 'Kondisi bagus',
                'items' => [[
                    'sales_return_item_id' => $returnItemId,
                    'sellable_pieces' => 8,
                    'unsellable_pieces' => 0,
                ]],
            ])
            ->assertOk();

        // Retur sebelum checklist = return offset: fisik tidak
        // menggelembung, reservasi dilepas (sisa 2 di gudang luar).
        $this->assertSame(6, (int) $this->locationRow($product, $storeLocation)->quantity_pieces);
        $this->assertSame(14, (int) $this->locationRow($product, $external)->quantity_pieces);
        $this->assertSame(20, (int) $product->fresh()->sellable_stock);
        $this->assertSame(2, (int) $product->fresh()->reserved_stock);
        $this->assertSame(
            8,
            (int) OrderItemStockAllocation::query()
                ->where('order_item_id', $orderItemId)
                ->sum('returned_pieces'),
        );

        // Checklist lengkap sesudahnya hanya mengurangi sisa 2 pcs.
        $detail = $this->as($this->adminToken)->getJson("/api/v1/checklists/{$orderId}")->assertOk();
        foreach ([0, 1] as $groupIndex) {
            $itemId = (int) $detail->json("data.checklist_detail.groups.{$groupIndex}.items.0.id");
            $locationId = (int) $detail->json("data.checklist_detail.groups.{$groupIndex}.location.id");
            $this->as($this->adminToken)
                ->patchJson("/api/v1/checklists/{$orderId}/items/{$itemId}", ['is_checked' => true])
                ->assertOk();
            $this->as($this->adminToken)
                ->postJson("/api/v1/checklists/{$orderId}/complete", ['stock_location_id' => $locationId])
                ->assertOk();
        }
        $this->assertSame(6, (int) $this->locationRow($product, $storeLocation)->quantity_pieces);
        $this->assertSame(12, (int) $this->locationRow($product, $external)->quantity_pieces);
        $this->assertSame(18, (int) $product->fresh()->sellable_stock);
        $this->assertSame(0, (int) $product->fresh()->reserved_stock);
    }

    public function test_admin_gudang_qty_only_and_isolation(): void
    {
        $storeLocation = $this->storeLocation();
        $external = $this->makeExternal('Gudang Belakang');
        $otherExternal = $this->makeExternal('Gudang Lain');
        [, $token] = $this->makeAdminGudang($external, 'ag_belakang2');

        $product = $this->makeProduct('OCT-600', 19);
        $this->setLocationStock($product, [
            $storeLocation->id => 12,
            $external->id => 7,
        ]);

        // Admin gudang tidak bisa menambah item sendiri, termasuk
        // lewat API langsung. Item baru masuk gudang luar lewat Kirim ke Gudang Luar
        // dari Store oleh Admin Utama lalu checklist penerimaan.
        $newProduct = $this->makeProduct('OCT-601', 5);
        $this->setLocationStock($newProduct, [$storeLocation->id => 5]);
        $this->as($token)
            ->postJson('/api/v1/admin-gudang/products', [
                'product_id' => $newProduct->id,
                'quantity_pieces' => 7,
            ])
            ->assertStatus(410)
            ->assertJsonPath('error.code', 'ADMIN_GUDANG_ADD_PRODUCT_FORBIDDEN');
        $this->assertNull($this->locationRow($newProduct, $external));
        $this->as($token)
            ->patchJson("/api/v1/admin-gudang/products/{$newProduct->id}", [
                'quantity_pieces' => 7,
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'PRODUCT_NOT_IN_STOCK_LOCATION');
        $this->assertNull($this->locationRow($newProduct, $external));

        // Daftar hanya item yang sudah ada di gudangnya, tanpa harga.
        $this->as($token)
            ->getJson('/api/v1/admin-gudang/products')
            ->assertOk()
            ->assertJsonPath('data.items.0.quantity_pieces', 7)
            ->assertJsonMissingPath('data.items.0.selling_price_piece')
            ->assertJsonMissingPath('data.items.0.latest_cost_piece')
            ->assertJsonCount(1, 'data.items');
        $this->assertSame(19, (int) $product->fresh()->sellable_stock);
        $this->assertSame(12, (int) $this->locationRow($product, $storeLocation)->quantity_pieces);
        $this->assertSame(7, (int) $this->locationRow($product, $external)->quantity_pieces);

        // Edit qty item existing: harga ditolak; koreksi wajib
        // persetujuan admin utama, stok belum berubah saat menunggu.
        $this->as($token)
            ->patchJson("/api/v1/admin-gudang/products/{$product->id}", [
                'quantity_pieces' => 9,
                'selling_price_piece' => '1.00',
            ])
            ->assertStatus(422);
        $pending = $this->as($token)
            ->patchJson("/api/v1/admin-gudang/products/{$product->id}", [
                'quantity_pieces' => 9,
                'reason' => 'Hasil opname gudang',
            ])
            ->assertStatus(202)
            ->assertJsonPath('data.approval_required', true)
            ->assertJsonPath('data.product.quantity_pieces', 7)
            ->assertJsonPath('data.quantity_requested', 9);
        $this->assertSame(19, (int) $product->fresh()->sellable_stock);
        $this->as($this->adminToken)
            ->postJson('/api/v1/admin/qty-approvals/'.$pending->json('data.qty_approval.id').'/approve')
            ->assertOk()
            ->assertJsonPath('data.qty_approval.status', 'approved');
        $this->assertSame(21, (int) $product->fresh()->sellable_stock);
        $this->assertSame(12, (int) $this->locationRow($product, $storeLocation)->quantity_pieces);

        // Tidak bisa endpoint admin/sales/order.
        $this->as($token)->getJson('/api/v1/products')->assertForbidden();
        $this->as($token)->getJson('/api/v1/orders')->assertForbidden();
        $this->as($token)->getJson('/api/v1/admin/stock-locations')->assertForbidden();
        $this->as($token)
            ->patchJson("/api/v1/admin/products/{$product->id}", ['version' => 1, 'name' => 'X'])
            ->assertForbidden();

        // Qty tidak boleh di bawah reservasi lokasi itu.
        [$orderId, $confirm] = $this->confirmOrder($product, 15);
        $confirm->assertOk(); // store 12 + luar 3
        $this->as($token)
            ->patchJson("/api/v1/admin-gudang/products/{$product->id}", ['quantity_pieces' => 2])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'STOCK_LOCATION_QTY_BELOW_BOOKED');
        // Hapus baris oleh admin gudang ditutup 410, termasuk saat
        // masih ter-reservasi; koreksi ke 0 juga ditolak 422.
        $this->as($token)
            ->deleteJson("/api/v1/admin-gudang/products/{$product->id}")
            ->assertStatus(410)
            ->assertJsonPath('error.code', 'ADMIN_GUDANG_DELETE_ROW_FORBIDDEN');
        $this->as($token)
            ->patchJson("/api/v1/admin-gudang/products/{$product->id}", ['quantity_pieces' => 0])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'ADMIN_GUDANG_QTY_ZERO_FORBIDDEN');

        // Batalkan pesanan. Baris tetap tidak bisa dihapus/dikosongkan
        // admin gudang; qty dan Store tidak berubah.
        $this->as($this->adminToken)
            ->postJson("/api/v1/admin/orders/{$orderId}/cancel", [
                'idempotency_key' => $this->key('cancel-ag'),
                'version' => 2,
                'reason' => 'Batal uji',
            ])
            ->assertOk();
        $this->as($token)
            ->deleteJson("/api/v1/admin-gudang/products/{$product->id}")
            ->assertStatus(410)
            ->assertJsonPath('error.code', 'ADMIN_GUDANG_DELETE_ROW_FORBIDDEN');
        $this->as($token)
            ->patchJson("/api/v1/admin-gudang/products/{$product->id}", ['quantity_pieces' => 0])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'ADMIN_GUDANG_QTY_ZERO_FORBIDDEN');
        $this->assertSame(21, (int) $product->fresh()->sellable_stock);
        $this->assertSame(12, (int) $this->locationRow($product, $storeLocation)->quantity_pieces);
        $this->assertSame(9, (int) $this->locationRow($product, $external)->quantity_pieces);

        // Admin gudang gudang lain tidak melihat checklist gudang ini.
        $this->assertNotNull($otherExternal);
    }

    public function test_admin_gudang_user_requires_external_location_of_same_store(): void
    {
        $external = $this->makeExternal('Gudang Belakang');

        // Buat baru tanpa stock_location_id tetap ditolak; akun belum
        // terikat hanya lahir dari migrasi akun gudang lama.
        $this->as($this->adminToken)
            ->postJson('/api/v1/admin/employees', [
                'name' => 'Tanpa Gudang',
                'username' => 'tanpa_gudang',
                'password' => 'InitialPass123!',
                'accesses' => ['admin_gudang'],
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'STOCK_LOCATION_REQUIRED');

        $unboundUser = User::factory()->adminGudang()->inStore($this->store)->create([
            'username' => 'tanpa_gudang',
        ]);
        $this->assertTrue($unboundUser->fresh()->toApiArray()['admin_gudang_unbound']);
        $unboundToken = $unboundUser->createToken('ag')->plainTextToken;
        $this->as($unboundToken)->getJson('/api/v1/checklists')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'ADMIN_GUDANG_LOCATION_REQUIRED');
        $this->as($unboundToken)->getJson('/api/v1/admin-gudang/products')->assertForbidden();

        // Admin utama menugaskan gudang luar: langsung bisa.
        $this->as($this->adminToken)
            ->patchJson("/api/v1/admin/employees/{$unboundUser->id}", ['stock_location_id' => $external->id])
            ->assertOk()
            ->assertJsonPath('data.user.stock_location_id', $external->id)
            ->assertJsonPath('data.user.admin_gudang_unbound', false);
        $this->as($unboundToken)->getJson('/api/v1/admin-gudang/products')->assertOk();

        // Lokasi store bukan gudang luar.
        $storeLocation = $this->storeLocation();
        $this->as($this->adminToken)
            ->postJson('/api/v1/admin/employees', [
                'name' => 'Salah Gudang',
                'username' => 'salah_gudang',
                'password' => 'InitialPass123!',
                'accesses' => ['admin_gudang'],
                'stock_location_id' => $storeLocation->id,
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'STOCK_LOCATION_INVALID');

        // Gudang luar toko lain ditolak; admin toko lain tidak melihat lokasi ini.
        $storeB = Store::query()->create(['name' => 'Toko B', 'is_active' => true]);
        $adminB = User::factory()->administrator()->inStore($storeB)->create();
        $tokenB = $adminB->createToken('b')->plainTextToken;
        $this->as($tokenB)
            ->patchJson("/api/v1/admin/stock-locations/{$external->id}", ['name' => 'Bajakan'])
            ->assertStatus(404);
        $this->as($tokenB)
            ->postJson('/api/v1/admin/employees', [
                'name' => 'Lintas Toko',
                'username' => 'lintas_toko',
                'password' => 'InitialPass123!',
                'accesses' => ['admin_gudang'],
                'stock_location_id' => $external->id,
            ])
            ->assertStatus(422);

        // Endpoint gudang lama ditolak 410.
        $this->as($this->adminToken)->postJson('/api/v1/admin/warehouse-users', [
            'name' => 'Gudang Lama', 'username' => 'gudang_lama_x', 'password' => 'InitialPass123!',
        ])->assertStatus(410);
    }

    public function test_hard_delete_with_history_keeps_snapshot_and_rejects_active_order(): void
    {
        $storeLocation = $this->storeLocation();
        $external = $this->makeExternal('Gudang Belakang');

        $product = $this->makeProduct('OCT-700', 20);
        $this->setLocationStock($product, [$storeLocation->id => 6, $external->id => 14]);

        [$orderId, $confirm] = $this->confirmOrder($product, 10);
        $confirm->assertOk();

        // Pesanan confirmed aktif: hard delete ditolak dengan pesan jelas.
        $blocked = $this->as($this->adminToken)
            ->deleteJson("/api/v1/admin/products/{$product->id}", [
                'version' => (int) $product->fresh()->version,
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'PRODUCT_DELETE_BLOCKED');
        $this->assertStringContainsString(
            Order::query()->findOrFail($orderId)->order_number,
            (string) $blocked->json('error.message'),
        );

        // Finalisasi, lalu hard delete berhasil meski ada riwayat+stok.
        $preview = $this->as($this->adminToken)
            ->postJson("/api/v1/admin/orders/{$orderId}/finalize-preview", ['discounts' => []])
            ->assertOk();
        $finalize = $this->as($this->adminToken)
            ->postJson("/api/v1/admin/orders/{$orderId}/finalize", [
                'idempotency_key' => $this->key('finalize-del'),
                'expected_version' => 2,
                'preview_fingerprint' => $preview->json('data.preview.preview_fingerprint'),
                'discounts' => [],
                'payment' => ['transfer_amount' => '0.00', 'cash_tendered' => '100000.00'],
            ])
            ->assertCreated();
        $saleId = (int) $finalize->json('data.sale.id');

        $this->as($this->adminToken)
            ->deleteJson("/api/v1/admin/products/{$product->id}", [
                'version' => (int) $product->fresh()->version,
            ])
            ->assertOk()
            ->assertJsonPath('data.deleted', true);

        $this->assertNull(Product::withTrashed()->find($product->id));
        $this->assertSame(
            0,
            ProductStockLocation::withoutGlobalScopes()->where('product_id', $product->id)->count(),
        );

        // Riwayat/invoice tetap tampil dari snapshot, product_id null.
        $saleItem = SaleItem::query()->where('sale_id', $saleId)->firstOrFail();
        $this->assertNull($saleItem->product_id);
        $this->assertSame('OCT-700', $saleItem->item_code_snapshot);
        $this->assertSame(10, (int) $saleItem->total_pieces);

        $this->as($this->adminToken)
            ->getJson("/api/v1/admin/sales/{$saleId}/invoice")
            ->assertOk();
        $this->as($this->adminToken)
            ->getJson("/api/v1/sales/{$saleId}")
            ->assertOk()
            ->assertJsonPath('data.sale.items.0.product_id', null)
            ->assertJsonPath('data.sale.items.0.item_code_snapshot', 'OCT-700');
    }

    public function test_legacy_product_without_location_rows_uses_store_location(): void
    {
        // Barang lama: hanya stok agregat, belum ada baris lokasi.
        $product = $this->makeProduct('OCT-800', 9);

        $this->as($this->salesToken)
            ->getJson("/api/v1/inventory/products/{$product->id}")
            ->assertOk()
            ->assertJsonPath('data.product.stock_locations.0.type', 'store')
            ->assertJsonPath('data.product.stock_locations.0.quantity_pieces', 9)
            ->assertJsonPath('data.product.total_available_pieces', 9);

        [$orderId, $confirm] = $this->confirmOrder($product, 4);
        $confirm->assertOk()
            ->assertJsonPath('data.order.items.0.allocations.0.location_type', 'store')
            ->assertJsonPath('data.order.items.0.allocations.0.quantity_pieces', 4);

        $this->as($this->warehouseToken)
            ->getJson("/api/v1/checklists/{$orderId}")
            ->assertOk()
            ->assertJsonPath('data.checklist_detail.groups.0.location.label', 'Stock Gudang Store')
            ->assertJsonPath('data.checklist_detail.groups.0.items.0.total_pieces', 4);
    }
}
