<?php

namespace Tests\Feature\Api\V1;

use App\Models\Product;
use App\Models\ProductStockLocation;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Semantik stok gudang luar admin_gudang = PINDAHAN dari store,
 * bukan stok baru: tambah/edit naik mengambil selisih dari stok
 * tersedia store, edit turun/hapus mengembalikan qty ke store,
 * total agregat selalu tetap, dan setiap pindahan tercatat sebagai
 * transfer (stock_transfers + pasangan stock_movements).
 */
class AdminGudangStockTransferSemanticsTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private User $admin;

    private User $sales;

    private string $adminToken;

    private string $salesToken;

    private StockLocation $storeLocation;

    private StockLocation $external;

    private User $adminGudang;

    private string $adminGudangToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = Store::query()->orderBy('id')->firstOrFail();
        $this->admin = User::factory()->administrator()->inStore($this->store)->create();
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

        $employee = $this->as($this->adminToken)
            ->postJson('/api/v1/admin/employees', [
                'name' => 'Admin Gudang Belakang',
                'username' => 'ag_semantik',
                'password' => 'InitialPass123!',
                'accesses' => ['admin_gudang'],
                'stock_location_id' => $this->external->id,
            ])
            ->assertCreated();
        $this->adminGudang = User::query()->findOrFail($employee->json('data.user.id'));
        $this->adminGudangToken = $this->adminGudang->createToken('ag')->plainTextToken;
    }

    private function as(string $token): static
    {
        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $this->defaultCookies = [];
        $this->flushSession();

        return $this->withToken($token);
    }

    private function makeProduct(string $code, int $storeQty): Product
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
            'sellable_stock' => $storeQty,
            'reserved_stock' => 0,
            'unsellable_stock' => 0,
            'is_active' => true,
            'version' => 1,
            'inventory_revision' => 1,
            'has_stock_history' => true,
        ])->save();

        ProductStockLocation::withoutGlobalScopes()->create([
            'store_id' => $this->store->id,
            'product_id' => $product->id,
            'stock_location_id' => $this->storeLocation->id,
            'quantity_pieces' => $storeQty,
            'reserved_pieces' => 0,
        ]);

        return $product->refresh();
    }

    private function locationQty(Product $product, StockLocation $location): ?int
    {
        $row = ProductStockLocation::withoutGlobalScopes()
            ->where('product_id', $product->id)
            ->where('stock_location_id', $location->id)
            ->first();

        return $row !== null ? (int) $row->quantity_pieces : null;
    }

    private function draftOrder(Product $product, int $qty): int
    {
        $draft = $this->as($this->salesToken)
            ->postJson('/api/v1/orders', [
                'idempotency_key' => 'draft-'.Str::lower(Str::random(12)),
                'customer_name' => 'Pelanggan Uji',
                'items' => [
                    ['product_id' => $product->id, 'input_quantity' => $qty, 'input_unit' => 'pcs'],
                ],
            ])
            ->assertCreated();

        return (int) $draft->json('data.order.id');
    }

    public function test_add_item_moves_stock_from_store_total_unchanged(): void
    {
        $product = $this->makeProduct('SEM-300', 300);

        $response = $this->as($this->adminGudangToken)
            ->postJson('/api/v1/admin-gudang/products', [
                'product_id' => $product->id,
                'quantity_pieces' => 5,
            ])
            ->assertCreated()
            ->assertJsonPath('data.quantity_before', 0)
            ->assertJsonPath('data.quantity_after', 5)
            ->assertJsonPath('data.store_quantity_before', 300)
            ->assertJsonPath('data.store_quantity_after', 295);

        // Store 300 -> 295, gudang luar +5, total tetap 300.
        $this->assertSame(295, $this->locationQty($product, $this->storeLocation));
        $this->assertSame(5, $this->locationQty($product, $this->external));
        $this->assertSame(300, (int) $product->fresh()->sellable_stock);

        // Log riwayat transfer: dari/ke, aktor, qty sebelum/sesudah
        // kedua lokasi, referensi transfer.
        $transferId = (int) $response->json('data.transfer_id');
        $this->assertGreaterThan(0, $transferId);
        $transfer = StockTransfer::withoutGlobalScopes()->findOrFail($transferId);
        $this->assertSame((int) $this->storeLocation->id, (int) $transfer->from_stock_location_id);
        $this->assertSame((int) $this->external->id, (int) $transfer->to_stock_location_id);
        $this->assertSame(5, (int) $transfer->quantity_pieces);
        $this->assertSame(300, (int) $transfer->from_balance_before);
        $this->assertSame(295, (int) $transfer->from_balance_after);
        $this->assertSame(0, (int) $transfer->to_balance_before);
        $this->assertSame(5, (int) $transfer->to_balance_after);
        $this->assertSame((int) $this->adminGudang->id, (int) $transfer->actor_id);

        $movements = StockMovement::withoutGlobalScopes()
            ->where('reference_type', 'stock_transfer')
            ->where('reference_id', $transferId)
            ->orderBy('id')
            ->get();
        $this->assertCount(2, $movements);
        [$out, $in] = [$movements[0], $movements[1]];
        $this->assertSame(StockMovement::TYPE_TRANSFER_OUT, $out->movement_type);
        $this->assertSame(-5, (int) $out->quantity_delta);
        $this->assertSame((int) $this->storeLocation->id, (int) $out->stock_location_id);
        $this->assertSame((int) $this->storeLocation->id, (int) $out->from_stock_location_id);
        $this->assertSame((int) $this->external->id, (int) $out->to_stock_location_id);
        $this->assertSame(300, (int) $out->location_balance_before);
        $this->assertSame(295, (int) $out->location_balance_after);
        $this->assertSame(300, (int) $out->balance_before);
        $this->assertSame(300, (int) $out->balance_after);
        $this->assertSame(StockMovement::TYPE_TRANSFER_IN, $in->movement_type);
        $this->assertSame(5, (int) $in->quantity_delta);
        $this->assertSame((int) $this->external->id, (int) $in->stock_location_id);
        $this->assertSame(0, (int) $in->location_balance_before);
        $this->assertSame(5, (int) $in->location_balance_after);
        $this->assertSame($out->pair_group_id, $in->pair_group_id);
        $this->assertSame((int) $this->adminGudang->id, (int) $in->actor_id);

        // Riwayat admin_gudang menampilkan transfer masuk gudangnya.
        $history = $this->as($this->adminGudangToken)
            ->getJson('/api/v1/admin-gudang/stock-movements?movement_type=transfer_in')
            ->assertOk();
        $this->assertSame($transferId, (int) $history->json('data.items.0.reference_id'));
    }

    public function test_edit_up_takes_difference_from_store_and_edit_down_returns_it(): void
    {
        $product = $this->makeProduct('SEM-EDIT', 300);

        $this->as($this->adminGudangToken)
            ->postJson('/api/v1/admin-gudang/products', [
                'product_id' => $product->id,
                'quantity_pieces' => 5,
            ])
            ->assertCreated();

        // Edit naik 5 -> 12: selisih 7 diambil dari store.
        $this->as($this->adminGudangToken)
            ->patchJson("/api/v1/admin-gudang/products/{$product->id}", ['quantity_pieces' => 12])
            ->assertOk()
            ->assertJsonPath('data.store_quantity_before', 295)
            ->assertJsonPath('data.store_quantity_after', 288);
        $this->assertSame(288, $this->locationQty($product, $this->storeLocation));
        $this->assertSame(12, $this->locationQty($product, $this->external));
        $this->assertSame(300, (int) $product->fresh()->sellable_stock);

        // Edit turun 12 -> 4: selisih 8 kembali ke store.
        $down = $this->as($this->adminGudangToken)
            ->patchJson("/api/v1/admin-gudang/products/{$product->id}", ['quantity_pieces' => 4])
            ->assertOk()
            ->assertJsonPath('data.store_quantity_before', 288)
            ->assertJsonPath('data.store_quantity_after', 296);
        $this->assertSame(296, $this->locationQty($product, $this->storeLocation));
        $this->assertSame(4, $this->locationQty($product, $this->external));
        $this->assertSame(300, (int) $product->fresh()->sellable_stock);

        $transfer = StockTransfer::withoutGlobalScopes()
            ->findOrFail((int) $down->json('data.transfer_id'));
        $this->assertSame((int) $this->external->id, (int) $transfer->from_stock_location_id);
        $this->assertSame((int) $this->storeLocation->id, (int) $transfer->to_stock_location_id);
        $this->assertSame(8, (int) $transfer->quantity_pieces);
        $this->assertSame(12, (int) $transfer->from_balance_before);
        $this->assertSame(4, (int) $transfer->from_balance_after);
        $this->assertSame(288, (int) $transfer->to_balance_before);
        $this->assertSame(296, (int) $transfer->to_balance_after);
    }

    public function test_delete_row_returns_all_quantity_to_store(): void
    {
        $product = $this->makeProduct('SEM-DEL', 300);

        $this->as($this->adminGudangToken)
            ->postJson('/api/v1/admin-gudang/products', [
                'product_id' => $product->id,
                'quantity_pieces' => 5,
            ])
            ->assertCreated();
        $this->assertSame(295, $this->locationQty($product, $this->storeLocation));

        $this->as($this->adminGudangToken)
            ->deleteJson("/api/v1/admin-gudang/products/{$product->id}")
            ->assertOk()
            ->assertJsonPath('data.removed_quantity_pieces', 5)
            ->assertJsonPath('data.returned_to_store_quantity_pieces', 5)
            ->assertJsonPath('data.store_quantity_before', 295)
            ->assertJsonPath('data.store_quantity_after', 300);

        $this->assertSame(300, $this->locationQty($product, $this->storeLocation));
        $this->assertNull($this->locationQty($product, $this->external));
        $this->assertSame(300, (int) $product->fresh()->sellable_stock);

        $transfer = StockTransfer::withoutGlobalScopes()
            ->where('product_id', $product->id)
            ->orderByDesc('id')
            ->firstOrFail();
        $this->assertSame((int) $this->external->id, (int) $transfer->from_stock_location_id);
        $this->assertSame((int) $this->storeLocation->id, (int) $transfer->to_stock_location_id);
        $this->assertSame(5, (int) $transfer->from_balance_before);
        $this->assertSame(0, (int) $transfer->from_balance_after);
        $this->assertSame(295, (int) $transfer->to_balance_before);
        $this->assertSame(300, (int) $transfer->to_balance_after);
    }

    public function test_add_and_edit_up_rejected_beyond_store_available_including_reservation(): void
    {
        $product = $this->makeProduct('SEM-RESV', 10);

        // Melebihi fisik store saja sudah ditolak, tanpa perubahan.
        $this->as($this->adminGudangToken)
            ->postJson('/api/v1/admin-gudang/products', [
                'product_id' => $product->id,
                'quantity_pieces' => 11,
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INSUFFICIENT_AVAILABLE_STOCK')
            ->assertJsonPath('error.details.available_pieces', 10)
            ->assertJsonPath('error.details.requested_pieces', 11);
        $this->assertSame(10, $this->locationQty($product, $this->storeLocation));
        $this->assertNull($this->locationQty($product, $this->external));

        // Reservasi pesanan confirmed 8 di store: tersedia tinggal 2.
        $orderId = $this->draftOrder($product, 8);
        $this->as($this->salesToken)
            ->postJson("/api/v1/orders/{$orderId}/confirm", [
                'idempotency_key' => 'confirm-'.Str::lower(Str::random(12)),
                'version' => 1,
            ])
            ->assertOk();

        $this->as($this->adminGudangToken)
            ->postJson('/api/v1/admin-gudang/products', [
                'product_id' => $product->id,
                'quantity_pieces' => 3,
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INSUFFICIENT_AVAILABLE_STOCK')
            ->assertJsonPath('error.details.physical_pieces', 10)
            ->assertJsonPath('error.details.reserved_pieces', 8)
            ->assertJsonPath('error.details.available_pieces', 2)
            ->assertJsonPath('error.details.requested_pieces', 3);
        $this->assertSame(10, $this->locationQty($product, $this->storeLocation));
        $this->assertNull($this->locationQty($product, $this->external));
        $this->assertSame(10, (int) $product->fresh()->sellable_stock);

        // Sebesar tersedia persis boleh: store fisik 8 (semua
        // ter-reservasi), gudang luar 2, total tetap 10.
        $this->as($this->adminGudangToken)
            ->postJson('/api/v1/admin-gudang/products', [
                'product_id' => $product->id,
                'quantity_pieces' => 2,
            ])
            ->assertCreated();
        $this->assertSame(8, $this->locationQty($product, $this->storeLocation));
        $this->assertSame(2, $this->locationQty($product, $this->external));

        // Edit naik berikutnya ditolak: tersedia store 0.
        $this->as($this->adminGudangToken)
            ->patchJson("/api/v1/admin-gudang/products/{$product->id}", ['quantity_pieces' => 3])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INSUFFICIENT_AVAILABLE_STOCK')
            ->assertJsonPath('error.details.available_pieces', 0)
            ->assertJsonPath('error.details.requested_pieces', 1);
        $this->assertSame(8, $this->locationQty($product, $this->storeLocation));
        $this->assertSame(2, $this->locationQty($product, $this->external));
        $this->assertSame(10, (int) $product->fresh()->sellable_stock);
    }

    public function test_add_rejected_beyond_store_available_including_draft_hold(): void
    {
        $product = $this->makeProduct('SEM-HOLD', 10);

        // Hold draft sales 8 di store: tersedia tinggal 2.
        $draftId = $this->draftOrder($product, 1);
        $this->as($this->salesToken)
            ->putJson("/api/v1/orders/{$draftId}/hold-line", [
                'idempotency_key' => 'hold-'.Str::lower(Str::random(12)),
                'version' => 1,
                'product_id' => $product->id,
                'input_quantity' => 8,
                'input_unit' => 'pcs',
            ])
            ->assertOk();

        $this->as($this->adminGudangToken)
            ->postJson('/api/v1/admin-gudang/products', [
                'product_id' => $product->id,
                'quantity_pieces' => 3,
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INSUFFICIENT_AVAILABLE_STOCK')
            ->assertJsonPath('error.details.physical_pieces', 10)
            ->assertJsonPath('error.details.held_pieces', 8)
            ->assertJsonPath('error.details.available_pieces', 2);
        $this->assertSame(10, $this->locationQty($product, $this->storeLocation));
        $this->assertNull($this->locationQty($product, $this->external));
        $this->assertSame(10, (int) $product->fresh()->sellable_stock);
    }

    public function test_products_payload_includes_store_available_pieces_without_prices(): void
    {
        // Barang katalog yang BELUM ada di gudang luar: fisik store
        // 20, reservasi confirmed 5, hold draft 3 -> tersedia store
        // 12. Dialog Tambah Barang harus sudah punya angka ini.
        $catalog = $this->makeProduct('SEM-AVAIL-CATALOG', 20);

        $orderId = $this->draftOrder($catalog, 5);
        $this->as($this->salesToken)
            ->postJson("/api/v1/orders/{$orderId}/confirm", [
                'idempotency_key' => 'confirm-'.Str::lower(Str::random(12)),
                'version' => 1,
            ])
            ->assertOk();

        $draftId = $this->draftOrder($catalog, 1);
        $this->as($this->salesToken)
            ->putJson("/api/v1/orders/{$draftId}/hold-line", [
                'idempotency_key' => 'hold-'.Str::lower(Str::random(12)),
                'version' => 1,
                'product_id' => $catalog->id,
                'input_quantity' => 3,
                'input_unit' => 'pcs',
            ])
            ->assertOk();

        $list = $this->as($this->adminGudangToken)
            ->getJson('/api/v1/admin-gudang/products?search=SEM-AVAIL-CATALOG')
            ->assertOk()
            ->assertJsonPath('data.items.0.in_stock_location', false)
            ->assertJsonPath('data.items.0.quantity_pieces', 0)
            ->assertJsonPath('data.items.0.store_available_pieces', 12)
            ->assertJsonMissingPath('data.items.0.selling_price_piece')
            ->assertJsonMissingPath('data.items.0.selling_price_box')
            ->assertJsonMissingPath('data.items.0.latest_cost_piece')
            ->assertJsonMissingPath('data.items.0.cost');

        // Rincian lokasi lain tidak dibuka: hanya entry gudang luar
        // sendiri, angka store hanya lewat store_available_pieces.
        $locations = $list->json('data.items.0.stock_locations');
        $this->assertCount(1, $locations);
        $this->assertSame((int) $this->external->id, (int) $locations[0]['id']);

        // Detail barang katalog yang sama membawa angka yang sama.
        $this->as($this->adminGudangToken)
            ->getJson("/api/v1/admin-gudang/products/{$catalog->id}")
            ->assertOk()
            ->assertJsonPath('data.product.in_stock_location', false)
            ->assertJsonPath('data.product.store_available_pieces', 12)
            ->assertJsonMissingPath('data.product.selling_price_piece')
            ->assertJsonMissingPath('data.product.latest_cost_piece');

        // Angka yang ditampilkan konsisten dengan batas transfer:
        // memindahkan 13 ditolak, 12 persis boleh.
        $this->as($this->adminGudangToken)
            ->postJson('/api/v1/admin-gudang/products', [
                'product_id' => $catalog->id,
                'quantity_pieces' => 13,
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INSUFFICIENT_AVAILABLE_STOCK')
            ->assertJsonPath('error.details.available_pieces', 12);

        // Barang yang sudah di gudang luar: response POST/PATCH dan
        // daftar has_stock memuat sisa tersedia store setelah
        // pindahan (store 300 -> tambah 5 -> tersedia 295 -> edit
        // naik ke 12 -> tersedia 288).
        $inWarehouse = $this->makeProduct('SEM-AVAIL-IN', 300);

        $this->as($this->adminGudangToken)
            ->postJson('/api/v1/admin-gudang/products', [
                'product_id' => $inWarehouse->id,
                'quantity_pieces' => 5,
            ])
            ->assertCreated()
            ->assertJsonPath('data.product.quantity_pieces', 5)
            ->assertJsonPath('data.product.store_available_pieces', 295)
            ->assertJsonMissingPath('data.product.selling_price_piece')
            ->assertJsonMissingPath('data.product.latest_cost_piece');

        $this->as($this->adminGudangToken)
            ->getJson('/api/v1/admin-gudang/products?has_stock=1&search=SEM-AVAIL-IN')
            ->assertOk()
            ->assertJsonPath('data.items.0.in_stock_location', true)
            ->assertJsonPath('data.items.0.quantity_pieces', 5)
            ->assertJsonPath('data.items.0.store_available_pieces', 295);

        $this->as($this->adminGudangToken)
            ->patchJson("/api/v1/admin-gudang/products/{$inWarehouse->id}", ['quantity_pieces' => 12])
            ->assertOk()
            ->assertJsonPath('data.product.quantity_pieces', 12)
            ->assertJsonPath('data.product.store_available_pieces', 288);
    }
}
