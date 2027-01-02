<?php

namespace Tests\Feature\Api\V1;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalesReturn;
use App\Models\SalesReturnItem;
use App\Models\StockHold;
use App\Models\Store;
use App\Models\User;
use App\Models\WarehouseChecklist;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminDashboardTest extends TestCase
{
    use RefreshDatabase;

    private Store $storeA;

    private Store $storeB;

    private User $adminA;

    private User $adminB;

    private User $salesA;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // 2026-12-25 10.00 WIB = 03.00 UTC.
        $nowUtc = CarbonImmutable::create(2026, 12, 25, 3, 0, 0, 'UTC');
        Carbon::setTestNow($nowUtc);
        CarbonImmutable::setTestNow($nowUtc);

        $this->storeA = Store::query()->orderBy('id')->firstOrFail();
        $this->storeB = Store::query()->create(['name' => 'Toko B', 'is_active' => true]);
        $this->adminA = User::factory()->administrator()->inStore($this->storeA)->create(['name' => 'Admin A']);
        $this->adminB = User::factory()->administrator()->inStore($this->storeB)->create(['name' => 'Admin B']);
        $this->salesA = User::factory()->sales()->inStore($this->storeA)->create(['name' => 'Sales A']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $this->defaultCookies = [];
        $this->flushSession();

        return $this->withToken($user->createToken('dash-'.uniqid())->plainTextToken);
    }

    private function nextSeq(): int
    {
        return ++$this->sequence;
    }

    private function createProduct(Store $store, string $code, string $name, array $overrides = []): Product
    {
        $product = new Product;
        $product->forceFill(array_merge([
            'store_id' => $store->id,
            'item_code' => $code,
            'name' => $name,
            'normalized_name' => Product::normalizeName($name),
            'pieces_per_box' => 10,
            'selling_price_piece' => '10000.00',
            'selling_price_box' => '95000.00',
            'sellable_stock' => 100,
            'reserved_stock' => 0,
            'unsellable_stock' => 0,
            'return_pending_inspection_stock' => 0,
            'latest_cost_piece' => '7000.00',
            'has_stock_history' => true,
            'is_active' => true,
            'version' => 1,
            'inventory_revision' => 1,
        ], $overrides));
        $product->save();

        return $product->refresh();
    }

    private function createOrder(Store $store, User $owner, string $status): Order
    {
        $order = new Order;
        $order->forceFill([
            'store_id' => $store->id,
            'order_number' => 'ORD-DASH-'.$this->nextSeq(),
            'status' => $status,
            'owner_id' => $owner->id,
            'customer_id' => null,
            'customer_type' => 'walk_in',
            'customer_name_snapshot' => 'Pelanggan Dashboard',
            'total_amount' => '0.00',
            'version' => 1,
        ]);
        $order->save();

        return $order->refresh();
    }

    private function createOrderItem(Order $order, Product $product, int $qty): OrderItem
    {
        $item = new OrderItem;
        $item->forceFill([
            'store_id' => $order->store_id,
            'order_id' => $order->id,
            'product_id' => $product->id,
            'item_code_snapshot' => $product->item_code,
            'product_name_snapshot' => $product->name,
            'input_quantity' => $qty,
            'input_unit' => 'pcs',
            'snapshot_pieces_per_box' => 10,
            'total_pieces' => $qty,
            'unit_price_snapshot' => '10000.00',
            'line_total' => number_format($qty * 10000, 2, '.', ''),
        ]);
        $item->save();

        return $item->refresh();
    }

    /**
     * Penjualan final satu item: harga 10.000/pcs, modal 7.000/pcs.
     */
    private function createSale(
        Store $store,
        User $admin,
        User $sales,
        Product $product,
        int $qty,
        CarbonImmutable $finalizedAtUtc,
        string $discount = '0.00',
    ): Sale {
        $gross = $qty * 10000;
        $net = $gross - (int) $discount;
        $cost = $qty * 7000;

        $order = $this->createOrder($store, $sales, Order::STATUS_FINALIZED);
        $orderItem = $this->createOrderItem($order, $product, $qty);

        $sale = new Sale;
        $sale->forceFill([
            'store_id' => $store->id,
            'sale_number' => 'SL-DASH-'.$this->nextSeq(),
            'order_id' => $order->id,
            'sales_owner_id' => $sales->id,
            'sales_owner_name_snapshot' => $sales->name,
            'finalized_by' => $admin->id,
            'customer_id' => null,
            'customer_type' => 'walk_in',
            'customer_name_snapshot' => 'Pelanggan '.$sale->sale_number,
            'gross_total' => number_format($gross, 2, '.', ''),
            'discount_total' => $discount,
            'net_total' => number_format($net, 2, '.', ''),
            'cost_total' => number_format($cost, 2, '.', ''),
            'gross_profit' => number_format($net - $cost, 2, '.', ''),
            'payment_method' => Sale::METHOD_CASH,
            'transfer_amount' => '0.00',
            'cash_tendered' => number_format($net, 2, '.', ''),
            'cash_applied' => number_format($net, 2, '.', ''),
            'change_amount' => '0.00',
            'paid_at' => $finalizedAtUtc,
            'finalized_at' => $finalizedAtUtc,
        ]);
        // customer_name_snapshot memakai nomor penjualan yang baru terisi.
        $sale->customer_name_snapshot = 'Pelanggan '.$sale->sale_number;
        $sale->save();

        $saleItem = new SaleItem;
        $saleItem->forceFill([
            'store_id' => $store->id,
            'sale_id' => $sale->id,
            'order_item_id' => $orderItem->id,
            'product_id' => $product->id,
            'item_code_snapshot' => $product->item_code,
            'product_name_snapshot' => $product->name,
            'input_quantity' => $qty,
            'input_unit' => 'pcs',
            'snapshot_pieces_per_box' => 10,
            'total_pieces' => $qty,
            'unit_price_snapshot' => '10000.00',
            'gross_line_amount' => number_format($gross, 2, '.', ''),
            'discount_amount' => $discount,
            'net_line_amount' => number_format($net, 2, '.', ''),
            'unit_cost_snapshot' => '7000.00',
            'line_cost_total' => number_format($cost, 2, '.', ''),
            'line_gross_profit' => number_format($net - $cost, 2, '.', ''),
        ]);
        $saleItem->save();

        return $sale->refresh();
    }

    private function createReturn(
        Sale $sale,
        User $admin,
        int $returnedPieces,
        string $refundDue,
        string $costReversal,
        string $inspectionStatus,
        CarbonImmutable $postedAtUtc,
    ): SalesReturn {
        $saleItem = SaleItem::withoutGlobalScopes()->where('sale_id', $sale->id)->firstOrFail();

        $ret = new SalesReturn;
        $ret->forceFill([
            'store_id' => $sale->store_id,
            'return_number' => 'RTN-DASH-'.$this->nextSeq(),
            'sale_id' => $sale->id,
            'order_id' => $sale->order_id,
            'sales_owner_id' => $sale->sales_owner_id,
            'sales_owner_name_snapshot' => $sale->sales_owner_name_snapshot,
            'customer_id' => null,
            'customer_type' => 'walk_in',
            'customer_name_snapshot' => $sale->customer_name_snapshot,
            'reason' => 'Retur uji dashboard',
            'status' => SalesReturn::STATUS_POSTED,
            'inspection_status' => $inspectionStatus,
            'refund_status' => SalesReturn::REFUND_PENDING,
            'gross_return_total' => $refundDue,
            'discount_allocated_total' => '0.00',
            'refund_due' => $refundDue,
            'refund_paid' => '0.00',
            'cost_reversal_total' => $costReversal,
            'total_returned_pieces' => $returnedPieces,
            'total_inspected_pieces' => $inspectionStatus === SalesReturn::INSPECTION_COMPLETED ? $returnedPieces : 0,
            'version' => 1,
            'created_by' => $admin->id,
            'posted_at' => $postedAtUtc,
        ]);
        $ret->save();

        $item = new SalesReturnItem;
        $item->forceFill([
            'store_id' => $sale->store_id,
            'sales_return_id' => $ret->id,
            'sale_item_id' => $saleItem->id,
            'product_id' => $saleItem->product_id,
            'item_code_snapshot' => $saleItem->item_code_snapshot,
            'product_name_snapshot' => $saleItem->product_name_snapshot,
            'sold_pieces' => (int) $saleItem->total_pieces,
            'returned_pieces' => $returnedPieces,
            'gross_return_amount' => $refundDue,
            'discount_allocated' => '0.00',
            'net_refund_amount' => $refundDue,
            'unit_cost_snapshot' => '7000.00',
            'cost_reversal_amount' => $costReversal,
        ]);
        $item->save();

        return $ret->refresh();
    }

    private function createChecklist(Order $order, string $status): void
    {
        $checklist = new WarehouseChecklist;
        $checklist->forceFill([
            'store_id' => $order->store_id,
            'order_id' => $order->id,
            'status' => $status,
            'completed_by' => null,
            'completed_at' => $status === WarehouseChecklist::STATUS_COMPLETED ? now() : null,
        ]);
        $checklist->save();
    }

    private function createHold(Order $order, Product $product, User $owner, int $pieces, bool $expired): void
    {
        $orderItem = $this->createOrderItem($order, $product, $pieces);

        $hold = new StockHold;
        $hold->forceFill([
            'store_id' => $order->store_id,
            'order_id' => $order->id,
            'order_item_id' => $orderItem->id,
            'product_id' => $product->id,
            'owner_id' => $owner->id,
            'held_pieces' => $pieces,
            'status' => StockHold::STATUS_ACTIVE,
            'hold_revision' => 1,
            'expires_at' => $expired ? now()->subHour() : now()->addHour(),
        ]);
        $hold->save();
    }

    public function test_admin_dashboard_seven_days_low_stock_pending_top_and_recent(): void
    {
        $at = fn (int $daysAgo): CarbonImmutable => CarbonImmutable::create(2026, 12, 25, 3, 0, 0, 'UTC')->subDays($daysAgo);

        $topProduct = $this->createProduct($this->storeA, 'TOP-001', 'Produk Terlaris');
        $secondProduct = $this->createProduct($this->storeA, 'SEC-001', 'Produk Kedua');

        // Penjualan 7 hari terakhir (19-25 Des) + 2 penjualan lebih lama.
        $saleToday = $this->createSale($this->storeA, $this->adminA, $this->salesA, $topProduct, 20, $at(0), '20000.00');
        $saleYesterday = $this->createSale($this->storeA, $this->adminA, $this->salesA, $secondProduct, 15, $at(1));
        $saleThreeDays = $this->createSale($this->storeA, $this->adminA, $this->salesA, $topProduct, 10, $at(3));
        $saleSixDays = $this->createSale($this->storeA, $this->adminA, $this->salesA, $topProduct, 5, $at(6));
        $saleSevenDays = $this->createSale($this->storeA, $this->adminA, $this->salesA, $secondProduct, 7, $at(7));
        $saleTenDays = $this->createSale($this->storeA, $this->adminA, $this->salesA, $secondProduct, 9, $at(10));

        // Retur terposting hari ini: mengurangi net & laba hari ini dan 7 hari.
        $this->createReturn($saleToday, $this->adminA, 3, '27000.00', '21000.00', SalesReturn::INSPECTION_PENDING, $at(0));
        // Retur lama untuk status inspeksi partial/completed (di luar periode).
        $this->createReturn($saleTenDays, $this->adminA, 1, '10000.00', '7000.00', SalesReturn::INSPECTION_PARTIAL, $at(10));
        $this->createReturn($saleSevenDays, $this->adminA, 1, '10000.00', '7000.00', SalesReturn::INSPECTION_COMPLETED, $at(7));

        // Checklist penjualan final: semua completed kecuali kemarin in_progress.
        foreach ([$saleToday, $saleThreeDays, $saleSixDays, $saleSevenDays, $saleTenDays] as $sale) {
            $this->createChecklist(Order::withoutGlobalScopes()->findOrFail($sale->order_id), WarehouseChecklist::STATUS_COMPLETED);
        }
        $this->createChecklist(Order::withoutGlobalScopes()->findOrFail($saleYesterday->order_id), WarehouseChecklist::STATUS_IN_PROGRESS);

        // Pesanan menunggu: 2 confirmed (satu tanpa checklist, satu pending),
        // draft dan cancelled tidak dihitung.
        $confirmedNoChecklist = $this->createOrder($this->storeA, $this->salesA, Order::STATUS_CONFIRMED);
        $confirmedPending = $this->createOrder($this->storeA, $this->salesA, Order::STATUS_CONFIRMED);
        $this->createChecklist($confirmedPending, WarehouseChecklist::STATUS_PENDING);
        $draft = $this->createOrder($this->storeA, $this->salesA, Order::STATUS_DRAFT);
        $this->createChecklist($draft, WarehouseChecklist::STATUS_PENDING);
        $this->createOrder($this->storeA, $this->salesA, Order::STATUS_CANCELLED);

        // Stok menipis: tersedia = layak jual - reservasi - hold aktif.
        $holdOrder = $this->createOrder($this->storeA, $this->salesA, Order::STATUS_DRAFT);
        // Tersedia 2 (20 - 14 reservasi - 4 hold aktif).
        $heldProduct = $this->createProduct($this->storeA, 'LOW-HOLD', 'Boneka Hold', [
            'sellable_stock' => 20,
            'reserved_stock' => 14,
        ]);
        $this->createHold($holdOrder, $heldProduct, $this->salesA, 4, expired: false);
        // Tersedia 5 mentah.
        $this->createProduct($this->storeA, 'LOW-005', 'Boneka Lima', ['sellable_stock' => 5]);
        // Tersedia 10 (30 - 20 reservasi) dan 11 (20 - 5 - 4 hold).
        $this->createProduct($this->storeA, 'LOW-010', 'Boneka Sepuluh', [
            'sellable_stock' => 30,
            'reserved_stock' => 20,
        ]);
        $elevenProduct = $this->createProduct($this->storeA, 'LOW-011', 'Boneka Sebelas', [
            'sellable_stock' => 20,
            'reserved_stock' => 5,
        ]);
        $this->createHold($holdOrder, $elevenProduct, $this->salesA, 4, expired: false);
        // Tepat 12 tidak menipis; hold kedaluwarsa tidak mengurangi.
        $twelveProduct = $this->createProduct($this->storeA, 'OK-012', 'Boneka Dua Belas', ['sellable_stock' => 12]);
        $this->createHold($holdOrder, $twelveProduct, $this->salesA, 5, expired: true);
        // Nonaktif tidak dihitung walau stok 1.
        $this->createProduct($this->storeA, 'OFF-001', 'Boneka Nonaktif', [
            'sellable_stock' => 1,
            'is_active' => false,
        ]);
        // Pengisi tersedia 1,3,4,6,7,8,9 (total menipis = 2+1+1+7+... lihat assert count).
        foreach ([1, 3, 4, 6, 7, 8, 9] as $available) {
            $this->createProduct($this->storeA, 'LOW-F'.$available, 'Filler 0'.$available, [
                'sellable_stock' => $available,
            ]);
        }

        // Data toko B tidak boleh bocor ke dashboard toko A.
        $salesB = User::factory()->sales()->inStore($this->storeB)->create(['name' => 'Sales B']);
        $productB = $this->createProduct($this->storeB, 'B-001', 'Produk Toko B', ['sellable_stock' => 0]);
        $saleB = $this->createSale($this->storeB, $this->adminB, $salesB, $productB, 100, $at(0));
        $this->createOrder($this->storeB, $salesB, Order::STATUS_CONFIRMED);
        $this->createReturn($saleB, $this->adminB, 1, '10000.00', '7000.00', SalesReturn::INSPECTION_PENDING, $at(10));

        $response = $this->as($this->adminA)->getJson('/api/v1/admin/dashboard')->assertOk();

        // Hari ini: net 180.000 - retur 27.000; laba 153.000 - (140.000 - 21.000).
        $response->assertJsonPath('data.today.date', '2026-12-25')
            ->assertJsonPath('data.today.net_sales', '153000.00')
            ->assertJsonPath('data.today.gross_profit', '34000.00')
            ->assertJsonPath('data.today.transactions', 1)
            ->assertJsonPath('data.today.pcs_sold', 20);

        // 7 hari: net 480.000 - 27.000; laba 453.000 - (350.000 - 21.000).
        $response->assertJsonPath('data.last_7_days.date_from', '2026-12-19')
            ->assertJsonPath('data.last_7_days.date_to', '2026-12-25')
            ->assertJsonPath('data.last_7_days.net_sales', '453000.00')
            ->assertJsonPath('data.last_7_days.gross_profit', '124000.00')
            ->assertJsonPath('data.last_7_days.transactions', 4)
            ->assertJsonPath('data.last_7_days.pcs_sold', 50);

        $daily = $response->json('data.last_7_days.daily');
        $this->assertCount(7, $daily);
        $this->assertSame(
            ['2026-12-19', '2026-12-20', '2026-12-21', '2026-12-22', '2026-12-23', '2026-12-24', '2026-12-25'],
            array_column($daily, 'date')
        );
        $this->assertSame('50000.00', $daily[0]['net_sales']);
        $this->assertSame('0.00', $daily[1]['net_sales']);
        $this->assertSame(0, $daily[1]['transactions']);
        $this->assertSame('0.00', $daily[2]['gross_profit']);
        $this->assertSame('100000.00', $daily[3]['net_sales']);
        $this->assertSame('0.00', $daily[4]['net_sales']);
        $this->assertSame('150000.00', $daily[5]['net_sales']);
        $this->assertSame('153000.00', $daily[6]['net_sales']);
        $this->assertSame(1, $daily[6]['transactions']);

        // Detail klik batang: transaksi hari terpilih saja, lengkap
        // nomor pesanan/status, dan hari tanpa transaksi kosong.
        $this->assertSame([], $daily[1]['recent_sales']);
        $this->assertCount(1, $daily[6]['recent_sales']);
        $this->assertSame($saleToday->id, $daily[6]['recent_sales'][0]['id']);
        $this->assertSame(
            Order::withoutGlobalScopes()->findOrFail($saleToday->order_id)->order_number,
            $daily[6]['recent_sales'][0]['order_number']
        );
        $this->assertSame(Order::STATUS_FINALIZED, $daily[6]['recent_sales'][0]['status']);
        $this->assertSame('180000.00', $daily[6]['recent_sales'][0]['net_total']);

        // Stok menipis: 11 produk <12 (hold 2, lima 5, sepuluh 10, sebelas 11,
        // pengisi 1/3/4/6/7/8/9), items maks 10 urut tersedia terkecil.
        $response->assertJsonPath('data.low_stock.threshold', 12)
            ->assertJsonPath('data.low_stock.count', 11);
        $lowItems = $response->json('data.low_stock.items');
        $this->assertCount(10, $lowItems);
        $this->assertSame([1, 2, 3, 4, 5, 6, 7, 8, 9, 10], array_column($lowItems, 'available_stock'));
        $held = collect($lowItems)->firstWhere('item_code', 'LOW-HOLD');
        $this->assertSame(20, $held['sellable_stock']);
        $this->assertSame(2, $held['available_stock']);
        $this->assertNull(collect($lowItems)->firstWhere('item_code', 'OK-012'));
        $this->assertNull(collect($lowItems)->firstWhere('item_code', 'OFF-001'));
        $this->assertNull(collect($lowItems)->firstWhere('item_code', 'B-001'));

        // Pending: 2 confirmed, retur pending+partial = 2,
        // checklist belum selesai = 2 confirmed + 1 finalized in_progress.
        $response->assertJsonPath('data.pending.orders_confirmed', 2)
            ->assertJsonPath('data.pending.returns_pending_inspection', 2)
            ->assertJsonPath('data.pending.warehouse_checklists_unfinished', 3);

        // Terlaris 7 hari dari pcs bersih: 35 terjual - 3 retur = 32.
        $top = $response->json('data.top_products');
        $this->assertCount(2, $top);
        $this->assertSame($topProduct->id, $top[0]['product_id']);
        $this->assertSame('TOP-001', $top[0]['item_code']);
        $this->assertSame(32, $top[0]['pcs_sold']);
        $this->assertSame('303000.00', $top[0]['net_sales']);
        $this->assertSame($secondProduct->id, $top[1]['product_id']);
        $this->assertSame(15, $top[1]['pcs_sold']);

        // Penjualan terakhir: 5 teratas urut finalized_at desc, toko A saja.
        $recent = $response->json('data.recent_sales');
        $this->assertCount(5, $recent);
        $this->assertSame(
            [$saleToday->id, $saleYesterday->id, $saleThreeDays->id, $saleSixDays->id, $saleSevenDays->id],
            array_column($recent, 'id')
        );
        $this->assertSame($saleToday->sale_number, $recent[0]['invoice_number']);
        $this->assertSame('Pelanggan '.$saleToday->sale_number, $recent[0]['customer_name']);
        $this->assertSame('Sales A', $recent[0]['sales_name']);
        $this->assertSame('180000.00', $recent[0]['net_total']);
        $this->assertNotNull($recent[0]['finalized_at']);

        // Dashboard toko B hanya melihat datanya sendiri.
        $responseB = $this->as($this->adminB)->getJson('/api/v1/admin/dashboard')->assertOk();
        $responseB->assertJsonPath('data.today.net_sales', '1000000.00')
            ->assertJsonPath('data.today.transactions', 1)
            ->assertJsonPath('data.low_stock.count', 1)
            ->assertJsonPath('data.pending.orders_confirmed', 1)
            ->assertJsonPath('data.pending.returns_pending_inspection', 1)
            // 1 confirmed tanpa checklist + 1 finalized tanpa checklist.
            ->assertJsonPath('data.pending.warehouse_checklists_unfinished', 2);
        $this->assertSame($saleB->id, $responseB->json('data.recent_sales.0.id'));
    }

    public function test_daily_recent_sales_are_limited_to_latest_ten(): void
    {
        $product = $this->createProduct($this->storeA, 'DASH-10', 'Produk Dashboard');
        $sales = [];
        for ($i = 0; $i < 11; $i++) {
            $sales[] = $this->createSale(
                $this->storeA,
                $this->adminA,
                $this->salesA,
                $product,
                1,
                CarbonImmutable::create(2026, 12, 25, 3, 0, 0, 'UTC')->addMinutes($i),
            );
        }

        $response = $this->as($this->adminA)->getJson('/api/v1/admin/dashboard')->assertOk();
        $today = $response->json('data.last_7_days.daily.6.recent_sales');

        $this->assertCount(10, $today);
        $this->assertSame($sales[10]->id, $today[0]['id']);
        $this->assertSame($sales[1]->id, $today[9]['id']);
    }

    public function test_sales_and_legacy_warehouse_are_rejected(): void
    {
        $warehouse = User::factory()->inStore($this->storeA)->create(['role' => 'warehouse']);

        $this->as($this->salesA)->getJson('/api/v1/admin/dashboard')->assertForbidden();
        $this->as($warehouse)->getJson('/api/v1/admin/dashboard')->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $this->getJson('/api/v1/admin/dashboard')->assertUnauthorized();
    }
}
