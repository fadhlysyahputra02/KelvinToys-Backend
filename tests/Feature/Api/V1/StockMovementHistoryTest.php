<?php

namespace Tests\Feature\Api\V1;

use App\Models\Order;
use App\Models\Product;
use App\Models\ProductStockLocation;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\Store;
use App\Models\User;
use App\Models\WarehouseChecklist;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Riwayat pergerakan sebagai daftar event: pasangan
 * transfer_out/transfer_in digabung satu event type=transfer
 * berlabel Bahasa Indonesia dengan lokasi asal/tujuan, saldo kedua
 * lokasi, total tetap, aktor, waktu, dan referensi; tipe lain
 * berlabel manusiawi (tidak snake_case mentah).
 *
 * Skenario bug: admin_gudang gudang1 memindahkan DUMMY-005 9 pcs
 * Store -> Gudang Luar 1; sebelumnya riwayat detail barang
 * menampilkan dua baris Transfer Masuk +9 dan Transfer Keluar -9
 * saldo 69->69 yang membingungkan.
 */
class StockMovementHistoryTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private User $admin;

    private string $adminToken;

    private StockLocation $storeLocation;

    private StockLocation $external;

    private User $adminGudang;

    private string $adminGudangToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = Store::query()->orderBy('id')->firstOrFail();
        $this->admin = User::factory()->administrator()->inStore($this->store)->create();
        $this->adminToken = $this->admin->createToken('admin')->plainTextToken;

        $response = $this->as($this->adminToken)->getJson('/api/v1/admin/stock-locations')->assertOk();
        $storeRow = collect($response->json('data.items'))->firstWhere('type', 'store');
        $this->assertNotNull($storeRow);
        $this->storeLocation = StockLocation::query()->findOrFail($storeRow['id']);

        $this->external = StockLocation::withoutGlobalScopes()->create([
            'store_id' => $this->store->id,
            'type' => StockLocation::TYPE_EXTERNAL,
            'name' => 'Gudang Luar 1',
            'is_active' => true,
        ]);

        $employee = $this->as($this->adminToken)
            ->postJson('/api/v1/admin/employees', [
                'name' => 'Gudang Satu',
                'username' => 'gudang1',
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

    /** Pindahkan 9 pcs DUMMY-005 Store -> Gudang Luar 1 oleh gudang1. */
    private function moveDummy005(): Product
    {
        $product = $this->makeProduct('DUMMY-005', 60);
        ProductStockLocation::withoutGlobalScopes()->create(['store_id'=>$this->store->id,'product_id'=>$product->id,'stock_location_id'=>$this->external->id,'quantity_pieces'=>9,'reserved_pieces'=>0,'transfer_reserved_pieces'=>0]);
        $product->sellable_stock = 69; $product->save();
        $order = $this->as($this->adminToken)->postJson('/api/v1/stock-transfer-orders/mutations', ['warehouse_stock_location_id'=>$this->external->id,'items'=>[['product_id'=>$product->id,'quantity_pieces'=>9]]])->assertCreated();
        $itemId = $order->json('data.items.0.id');
        $this->as($this->adminGudangToken)->postJson('/api/v1/stock-transfer-orders/'.$order->json('data.id').'/handover', ['items'=>[['item_id'=>$itemId,'quantity_pieces'=>9]]])->assertOk();
        $this->as($this->adminToken)->postJson('/api/v1/stock-transfer-orders/'.$order->json('data.id').'/receive', ['items'=>[['item_id'=>$itemId,'quantity_pieces'=>9]]])->assertOk();
        return $product;
    }

    public function test_transfer_pair_is_one_event_with_both_location_balances(): void
    {
        $product = $this->moveDummy005();

        $history = $this->as($this->adminToken)
            ->getJson('/api/v1/admin/inventory/movements?product_id='.$product->id)
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1);

        $items = $history->json('data.items');
        $this->assertCount(1, $items);
        $event = $items[0];

        $this->assertSame('transfer', $event['type']);
        $this->assertSame('transfer', $event['movement_type']);
        $this->assertSame(['transfer_out', 'transfer_in'], $event['legacy_movement_types']);
        $this->assertCount(2, $event['movement_ids']);
        $this->assertSame('Transfer stok', $event['label']);
        $this->assertSame(9, $event['quantity']);
        // Tanpa filter lokasi total tidak berubah: delta 0, arah null.
        $this->assertSame(0, $event['quantity_delta']);
        $this->assertNull($event['direction']);
        $this->assertNull($event['quantity_delta_for_location']);

        $this->assertSame(
            ['id' => (int) $this->external->id, 'type' => 'external', 'name' => 'Gudang Luar 1', 'label' => 'Stock Gudang Luar Gudang Luar 1'],
            $event['from_location'],
        );
        $this->assertSame(
            ['id' => (int) $this->storeLocation->id, 'type' => 'store', 'name' => 'Store', 'label' => 'Stock Gudang Store'],
            $event['to_location'],
        );
        $this->assertSame(9, $event['from_balance_before']);
        $this->assertSame(0, $event['from_balance_after']);
        $this->assertSame(60, $event['to_balance_before']);
        $this->assertSame(69, $event['to_balance_after']);
        $this->assertSame(69, $event['total_before']);
        $this->assertSame(69, $event['total_after']);
        $this->assertSame(69, $event['balance_before']);
        $this->assertSame(69, $event['balance_after']);

        $this->assertSame('DUMMY-005', $event['product']['item_code']);
        $this->assertSame('Barang DUMMY-005', $event['product']['name']);
        $this->assertSame('DUMMY-005', $event['item_code_snapshot']);
        $this->assertSame('Barang DUMMY-005', $event['product_name_snapshot']);

        $this->assertSame((int) $this->admin->id, $event['actor']['id']);

        $this->assertNotNull($event['occurred_at']);
        $this->assertSame($event['occurred_at'], $event['created_at']);
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/',
            $event['occurred_at'],
        );

        $this->assertGreaterThan(0, $event['transfer_id']);
        $this->assertSame('transfer:'.$event['transfer_id'], $event['event_id']);
        $this->assertSame('stock_transfer_order', $event['reference_type']);
        $this->assertSame($event['transfer_id'], $event['reference_id']);
        $this->assertSame('stock_transfer_order', $event['reference']['type']);
        $this->assertSame($event['transfer_id'], $event['reference']['id']);
        $this->assertSame('Transfer stok #'.$event['transfer_id'], $event['reference']['label']);
    }

    public function test_location_filters_show_same_merged_transfer_event_once(): void
    {
        $product = $this->moveDummy005();

        $toStore = $this->as($this->adminToken)
            ->getJson('/api/v1/admin/inventory/movements?product_id='.$product->id
                .'&stock_location_id='.$this->storeLocation->id)
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->json('data.items.0');
        $this->assertSame('transfer', $toStore['type']);
        $this->assertSame('in', $toStore['direction']);
        $this->assertSame(9, $toStore['quantity']);
        $this->assertSame(9, $toStore['quantity_delta']);
        $this->assertSame(9, $toStore['quantity_delta_for_location']);
        $this->assertSame((int) $this->storeLocation->id, $toStore['stock_location_id']);
        $this->assertSame(60, $toStore['location_balance_before']);
        $this->assertSame(69, $toStore['location_balance_after']);
        $this->assertSame('Gudang Luar 1', $toStore['from_location']['name']);

        $fromExternal = $this->as($this->adminToken)
            ->getJson('/api/v1/admin/inventory/movements?product_id='.$product->id
                .'&stock_location_id='.$this->external->id)
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->json('data.items.0');
        // Event yang sama persis, dibaca dari sisi gudang luar.
        $this->assertSame($toStore['event_id'], $fromExternal['event_id']);
        $this->assertSame($toStore['transfer_id'], $fromExternal['transfer_id']);
        $this->assertSame('out', $fromExternal['direction']);
        $this->assertSame(-9, $fromExternal['quantity_delta']);
        $this->assertSame(-9, $fromExternal['quantity_delta_for_location']);
        $this->assertSame((int) $this->external->id, $fromExternal['stock_location_id']);
        $this->assertSame(9, $fromExternal['location_balance_before']);
        $this->assertSame(0, $fromExternal['location_balance_after']);
        $this->assertSame('Store', $fromExternal['to_location']['name']);
        $this->assertSame(9, $fromExternal['from_balance_before']);
        $this->assertSame(0, $fromExternal['from_balance_after']);
        $this->assertSame(69, $fromExternal['total_before']);
        $this->assertSame(69, $fromExternal['total_after']);

        // Filter tipe lama/baru ketiganya memilih event gabungan satu kali.
        foreach (['transfer', 'transfer_out', 'transfer_in'] as $type) {
            $this->as($this->adminToken)
                ->getJson('/api/v1/admin/inventory/movements?product_id='.$product->id
                    .'&movement_type='.$type)
                ->assertOk()
                ->assertJsonPath('data.pagination.total', 1)
                ->assertJsonPath('data.items.0.type', 'transfer')
                ->assertJsonPath('data.items.0.label', 'Transfer stok');
        }

        // Admin_gudang melihat event yang sama dari sisi gudangnya.
        $own = $this->as($this->adminGudangToken)
            ->getJson('/api/v1/admin-gudang/stock-movements?product_id='.$product->id)
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->json('data.items.0');
        $this->assertSame($toStore['event_id'], $own['event_id']);
        $this->assertSame('out', $own['direction']);
        $this->assertSame($this->admin->username, $own['actor']['username']);
        $this->assertSame('Gudang Luar 1', $own['from_location']['name']);
        $this->assertSame('Store', $own['to_location']['name']);
    }

    public function test_all_movement_types_have_indonesian_labels_actor_time_and_reference(): void
    {
        $product = $this->makeProduct('LBL-001', 50);

        $order = Order::withoutGlobalScopes()->create([
            'store_id' => $this->store->id,
            'order_number' => 'ORD-LBL-001',
            'status' => Order::STATUS_CONFIRMED,
            'owner_id' => $this->admin->id,
            'customer_type' => Order::CUSTOMER_TYPE_MANUAL,
            'customer_name_snapshot' => 'Pelanggan Uji',
            'total_amount' => '100000',
            'version' => 1,
            'confirmed_at' => now(),
        ]);
        $checklist = WarehouseChecklist::withoutGlobalScopes()->create([
            'store_id' => $this->store->id,
            'order_id' => $order->id,
            'stock_location_id' => $this->external->id,
            'status' => WarehouseChecklist::STATUS_COMPLETED,
        ]);

        // [movement_type, label, delta, bucket, reference_type, reference_id, lokasi]
        $rows = [
            ['sale', 'Penjualan', -2, 'sellable', 'order', $order->id, $this->storeLocation],
            ['restock', 'Penerimaan stok', 10, 'sellable', 'stock_receipt', 77, $this->storeLocation],
            ['initial_stock', 'Stok awal', 50, 'sellable', 'stock_receipt', 76, $this->storeLocation],
            ['checklist_deduction', 'Checklist pesanan', -3, 'sellable', 'warehouse_checklist', $checklist->id, $this->external],
            ['stock_adjustment', 'Koreksi stok', -1, 'sellable', 'stock_operation', 55, $this->storeLocation],
            ['return_received', 'Retur diterima', 4, 'return_pending_inspection', 'sales_return', 31, null],
            ['return_inspection_out', 'Pemeriksaan retur selesai', -4, 'return_pending_inspection', 'sales_return_inspection', 32, null],
            ['return_inspection_sellable', 'Retur layak jual', 3, 'sellable', 'sales_return_inspection', 32, $this->storeLocation],
            ['return_inspection_unsellable', 'Retur tidak layak jual', 1, 'unsellable', 'sales_return_inspection', 32, null],
            ['return_offset', 'Retur layak jual (offset reservasi)', 0, 'sellable', 'sales_return_inspection', 32, $this->external],
            ['reservation_released', 'Reservasi dilepas', 0, 'sellable', 'order', $order->id, $this->storeLocation],
            ['cancel_restock', 'Stok kembali dari pesanan batal', 2, 'sellable', 'order', $order->id, $this->storeLocation],
            ['revision_restock', 'Stok kembali dari revisi pesanan', 1, 'sellable', 'order', $order->id, $this->storeLocation],
            ['mark_unsellable', 'Ditandai tidak layak jual', -2, 'sellable', 'stock_operation', 56, $this->storeLocation],
            ['receive_unsellable', 'Penerimaan stok tidak layak jual', 2, 'unsellable', 'stock_operation', 57, $this->storeLocation],
            ['restore_sellable', 'Dikembalikan layak jual', 2, 'sellable', 'stock_operation', 58, $this->storeLocation],
            ['write_off_unsellable', 'Penghapusan stok tidak layak jual', -2, 'unsellable', 'stock_operation', 59, $this->storeLocation],
            ['external_warehouse_adjustment', 'Penyesuaian stok gudang luar', 0, 'sellable', 'stock_location', $this->external->id, $this->external],
            ['external_warehouse_stock_removed', 'Barang dihapus dari gudang luar', 0, 'sellable', 'stock_location', $this->external->id, $this->external],
        ];

        foreach ($rows as [$type, $label, $delta, $bucket, $referenceType, $referenceId, $location]) {
            StockMovement::withoutGlobalScopes()->create([
                'store_id' => $this->store->id,
                'product_id' => $product->id,
                'stock_location_id' => $location?->id,
                'from_stock_location_id' => $delta < 0 ? $location?->id : null,
                'to_stock_location_id' => $delta > 0 ? $location?->id : null,
                'location_balance_before' => $location !== null ? 50 : null,
                'location_balance_after' => $location !== null ? 50 + $delta : null,
                'item_code_snapshot' => $product->item_code,
                'product_name_snapshot' => $product->name,
                'stock_bucket' => $bucket,
                'movement_type' => $type,
                'quantity_delta' => $delta,
                'balance_before' => 50,
                'balance_after' => 50 + $delta,
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
                'actor_id' => $this->admin->id,
                'notes' => 'Uji label '.$type,
            ]);
        }

        $items = $this->as($this->adminToken)
            ->getJson('/api/v1/admin/inventory/movements?product_id='.$product->id.'&per_page=100')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', count($rows))
            ->json('data.items');

        $byType = collect($items)->keyBy('type');
        foreach ($rows as [$type, $label, $delta, $bucket, $referenceType, $referenceId, $location]) {
            $event = $byType->get($type);
            $this->assertNotNull($event, "Event {$type} tidak tampil.");
            $this->assertSame($label, $event['label'], "Label {$type}");
            $this->assertStringNotContainsString('_', $event['label']);
            $this->assertSame($type, $event['movement_type']);
            $this->assertSame(abs($delta), $event['quantity']);
            $this->assertSame($delta, $event['quantity_delta']);
            $this->assertSame($delta > 0 ? 'in' : ($delta < 0 ? 'out' : 'none'), $event['direction']);
            $this->assertSame($bucket, $event['stock_bucket']);
            $this->assertStringNotContainsString('_', $event['stock_bucket_label']);
            $this->assertSame((int) $this->admin->id, $event['actor']['id']);
            $this->assertSame($this->admin->name, $event['actor']['name']);
            $this->assertSame($this->admin->username, $event['actor']['username']);
            $this->assertNotNull($event['occurred_at']);
            $this->assertSame($referenceType, $event['reference']['type']);
            $this->assertSame((int) $referenceId, $event['reference']['id']);
            $this->assertStringNotContainsString('_', $event['reference']['label']);
            $this->assertSame(50, $event['total_before']);
            $this->assertSame(50 + $delta, $event['total_after']);
            if ($location !== null) {
                $this->assertSame((int) $location->id, $event['location']['id']);
                $this->assertSame($location->name, $event['location']['name']);
                $this->assertSame(50, $event['location_balance_before']);
                $this->assertSame(50 + $delta, $event['location_balance_after']);
            }
        }

        // Referensi pesanan/checklist membawa nomor + order_id.
        $sale = $byType->get('sale');
        $this->assertSame((int) $order->id, $sale['order_id']);
        $this->assertSame('ORD-LBL-001', $sale['reference']['number']);
        $this->assertSame('Pesanan ORD-LBL-001', $sale['reference']['label']);

        $checklistEvent = $byType->get('checklist_deduction');
        $this->assertSame((int) $checklist->id, $checklistEvent['checklist_id']);
        $this->assertSame((int) $order->id, $checklistEvent['order_id']);
        $this->assertSame('ORD-LBL-001', $checklistEvent['reference']['order_number']);
        $this->assertSame('Checklist pesanan ORD-LBL-001', $checklistEvent['reference']['label']);
        $this->assertSame('Gudang Luar 1', $checklistEvent['from_location']['name']);
        $this->assertNull($checklistEvent['to_location']);
        $this->assertSame(50, $checklistEvent['from_balance_before']);
        $this->assertSame(47, $checklistEvent['from_balance_after']);

        // Retur layak jual: tujuan lokasi asal + saldo lokasi terkait.
        $sellable = $byType->get('return_inspection_sellable');
        $this->assertSame('Store', $sellable['to_location']['name']);
        $this->assertNull($sellable['from_location']);
        $this->assertSame(50, $sellable['to_balance_before']);
        $this->assertSame(53, $sellable['to_balance_after']);
        $this->assertSame(32, $sellable['sales_return_inspection_id']);
    }
}
