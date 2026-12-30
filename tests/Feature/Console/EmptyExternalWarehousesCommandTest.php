<?php

namespace Tests\Feature\Console;

use App\Models\AuditLog;
use App\Models\Product;
use App\Models\ProductStockLocation;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmptyExternalWarehousesCommandTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private StockLocation $storeLoc;

    private StockLocation $external;

    private User $adminGudang;

    protected function setUp(): void
    {
        parent::setUp();
        $this->store = Store::query()->orderBy('id')->firstOrFail();
        $this->storeLoc = StockLocation::withoutGlobalScopes()
            ->where('store_id', $this->store->id)->where('type', 'store')->firstOrFail();
        $this->external = StockLocation::withoutGlobalScopes()->create([
            'store_id' => $this->store->id, 'type' => 'external', 'name' => 'CC-02', 'is_active' => true,
        ]);
        $this->adminGudang = User::factory()->adminGudang($this->external->id)
            ->inStore($this->store)->create(['username' => 'ag_kosongkan']);
    }

    private function product(Store $store, StockLocation $storeLoc, StockLocation $external, string $code, int $storeQty, int $extQty, int $reserved = 0): Product
    {
        $p = new Product;
        $p->forceFill([
            'store_id' => $store->id, 'item_code' => $code, 'name' => 'Barang '.$code,
            'normalized_name' => Product::normalizeName('Barang '.$code),
            'pieces_per_box' => 12, 'selling_price_piece' => '10000', 'selling_price_box' => '110000',
            'sellable_stock' => $storeQty + $extQty, 'reserved_stock' => $reserved,
            'is_active' => true, 'version' => 1, 'inventory_revision' => 1, 'has_stock_history' => true,
        ])->save();
        ProductStockLocation::withoutGlobalScopes()->create([
            'store_id' => $store->id, 'product_id' => $p->id, 'stock_location_id' => $storeLoc->id,
            'quantity_pieces' => $storeQty, 'reserved_pieces' => 0, 'transfer_reserved_pieces' => 0,
        ]);
        ProductStockLocation::withoutGlobalScopes()->create([
            'store_id' => $store->id, 'product_id' => $p->id, 'stock_location_id' => $external->id,
            'quantity_pieces' => $extQty, 'reserved_pieces' => $reserved, 'transfer_reserved_pieces' => 0,
        ]);

        return $p->refresh();
    }

    private function qty(Product $p, StockLocation $l): int
    {
        return (int) ProductStockLocation::withoutGlobalScopes()
            ->where('product_id', $p->id)->where('stock_location_id', $l->id)->value('quantity_pieces');
    }

    public function test_dry_run_tidak_mengubah_data(): void
    {
        $p = $this->product($this->store, $this->storeLoc, $this->external, 'KOS-1', 10, 7);

        $this->artisan('app:empty-external-warehouses', ['--dry-run' => true])
            ->expectsOutputToContain('MODE DRY-RUN')
            ->assertExitCode(0);

        $this->assertSame(7, $this->qty($p, $this->external));
        $this->assertSame(17, (int) $p->fresh()->sellable_stock);
    }

    public function test_force_mengosongkan_hanya_gudang_luar_store_gudang_akun_tetap(): void
    {
        $p = $this->product($this->store, $this->storeLoc, $this->external, 'KOS-2', 10, 7);

        $this->artisan('app:empty-external-warehouses', ['--force' => true])->assertExitCode(0);

        $this->assertSame(0, $this->qty($p, $this->external));
        $this->assertSame(10, $this->qty($p, $this->storeLoc));
        $this->assertSame(10, (int) $p->fresh()->sellable_stock);
        $this->assertNotNull(StockLocation::withoutGlobalScopes()->find($this->external->id));
        $this->assertNotNull(User::query()->find($this->adminGudang->id));
        $this->assertSame(1, StockMovement::withoutGlobalScopes()
            ->where('movement_type', 'external_warehouse_emptied')->count());
        $this->assertSame(1, AuditLog::withoutGlobalScopes()
            ->where('action', 'external_warehouses.emptied')->count());
    }

    public function test_konfirmasi_interaktif_ditolak_tidak_mengubah(): void
    {
        $p = $this->product($this->store, $this->storeLoc, $this->external, 'KOS-3', 5, 5);

        $this->artisan('app:empty-external-warehouses')
            ->expectsConfirmation('Kosongkan stok gudang luar sesuai ringkasan di atas?', 'no')
            ->assertExitCode(0);

        $this->assertSame(5, $this->qty($p, $this->external));
    }

    public function test_reservasi_aktif_menolak_dan_stok_tetap(): void
    {
        $p = $this->product($this->store, $this->storeLoc, $this->external, 'KOS-4', 10, 7, reserved: 3);

        $this->artisan('app:empty-external-warehouses', ['--force' => true])->assertExitCode(1);

        $this->assertSame(7, $this->qty($p, $this->external));
        $this->assertSame(17, (int) $p->fresh()->sellable_stock);
    }

    public function test_isolasi_store_dengan_opsi_store(): void
    {
        $p1 = $this->product($this->store, $this->storeLoc, $this->external, 'KOS-5', 10, 7);

        $store2 = Store::query()->create(['name' => 'Toko Dua']);
        $storeLoc2 = StockLocation::withoutGlobalScopes()->create([
            'store_id' => $store2->id, 'type' => 'store', 'name' => 'Store', 'is_active' => true,
        ]);
        $external2 = StockLocation::withoutGlobalScopes()->create([
            'store_id' => $store2->id, 'type' => 'external', 'name' => 'GD-2', 'is_active' => true,
        ]);
        $p2 = $this->product($store2, $storeLoc2, $external2, 'KOS-6', 4, 9);

        $this->artisan('app:empty-external-warehouses', [
            '--force' => true, '--store' => (string) $this->store->id,
        ])->assertExitCode(0);

        $this->assertSame(0, $this->qty($p1, $this->external));
        $this->assertSame(9, $this->qty($p2, $external2));
        $this->assertSame(13, (int) $p2->fresh()->sellable_stock);
    }
}
