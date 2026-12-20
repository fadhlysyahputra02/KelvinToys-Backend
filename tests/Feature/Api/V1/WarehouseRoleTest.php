<?php

namespace Tests\Feature\Api\V1;

use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\StockOperation;
use App\Models\Store;
use App\Models\User;
use App\Models\WarehouseChecklist;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class WarehouseRoleTest extends TestCase
{
    use RefreshDatabase;

    private Store $storeA;

    private Store $storeB;

    private User $admin;

    private User $sales;

    private User $warehouse;

    private string $adminToken;

    private string $salesToken;

    private string $warehouseToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->storeA = Store::query()->orderBy('id')->firstOrFail();
        $this->storeB = Store::query()->create(['name' => 'Toko B', 'is_active' => true]);

        $this->admin = User::factory()->administrator()->inStore($this->storeA)->create();
        $this->sales = User::factory()->sales()->inStore($this->storeA)->create();
        $this->warehouse = User::factory()->warehouse()->inStore($this->storeA)->create([
            'username' => 'gudang_satu',
        ]);

        $this->adminToken = $this->admin->createToken('admin')->plainTextToken;
        $this->salesToken = $this->sales->createToken('sales')->plainTextToken;
        $this->warehouseToken = $this->warehouse->createToken('gudang')->plainTextToken;
    }

    private function as(string $token): static
    {
        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $this->defaultCookies = [];
        $this->flushSession();

        return $this->withToken($token);
    }

    private function makeProduct(Store $store, string $code, int $sellable = 100, int $reserved = 0): Product
    {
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
            'sellable_stock' => $sellable,
            'reserved_stock' => $reserved,
            'unsellable_stock' => 5,
            'is_active' => true,
            'version' => 1,
            'inventory_revision' => 1,
            'has_stock_history' => true,
        ])->save();

        return $product;
    }

    /**
     * @param  list<array{0: Product, 1: int, 2: string}>  $lines  [product, qty, unit]
     */
    private function makeOrder(Store $store, User $owner, string $status, array $lines): Order
    {
        $order = Order::withoutGlobalScopes()->create([
            'store_id' => $store->id,
            'order_number' => 'ORD-'.Str::upper(Str::random(8)),
            'status' => $status,
            'owner_id' => $owner->id,
            'customer_type' => Order::CUSTOMER_TYPE_MANUAL,
            'customer_name_snapshot' => 'Pelanggan Uji',
            'total_amount' => '100000',
            'version' => 1,
            'confirmed_at' => $status === Order::STATUS_DRAFT ? null : now(),
            'finalized_at' => $status === Order::STATUS_FINALIZED ? now() : null,
            'cancelled_at' => $status === Order::STATUS_CANCELLED ? now() : null,
        ]);

        foreach ($lines as [$product, $qty, $unit]) {
            OrderItem::withoutGlobalScopes()->create([
                'store_id' => $store->id,
                'order_id' => $order->id,
                'product_id' => $product->id,
                'item_code_snapshot' => $product->item_code,
                'product_name_snapshot' => $product->name,
                'input_quantity' => $qty,
                'input_unit' => $unit,
                'snapshot_pieces_per_box' => $product->pieces_per_box,
                'total_pieces' => $unit === OrderItem::UNIT_BOX ? $qty * $product->pieces_per_box : $qty,
                'unit_price_snapshot' => '10000',
                'line_total' => '10000',
            ]);
        }

        return $order;
    }

    public function test_admin_manages_warehouse_accounts_scoped_to_store(): void
    {
        $create = $this->as($this->adminToken)->postJson('/api/v1/admin/warehouse-users', [
            'name' => 'Budi Gudang',
            'username' => 'budi_gudang',
            'password' => 'InitialPass123!',
            'role' => 'administrator',
        ])->assertCreated()
            ->assertJsonPath('data.user.role', 'warehouse')
            ->assertJsonPath('data.user.store_id', $this->storeA->id);
        $id = (int) $create->json('data.user.id');

        $this->as($this->adminToken)->getJson('/api/v1/admin/warehouse-users')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 2);

        $this->as($this->adminToken)->patchJson("/api/v1/admin/warehouse-users/{$id}", [
            'name' => 'Budi Gudang Baru',
        ])->assertOk()->assertJsonPath('data.user.name', 'Budi Gudang Baru');

        // Admin toko lain tidak melihat/mengubah akun gudang toko ini.
        $adminB = User::factory()->administrator()->inStore($this->storeB)->create();
        $tokenB = $adminB->createToken('b')->plainTextToken;
        $this->as($tokenB)->patchJson("/api/v1/admin/warehouse-users/{$id}", ['name' => 'X'])
            ->assertNotFound();
        $this->as($tokenB)->getJson('/api/v1/admin/warehouse-users')
            ->assertOk()->assertJsonPath('data.pagination.total', 0);

        // Sales & gudang tidak bisa mengelola akun.
        $this->as($this->salesToken)->getJson('/api/v1/admin/warehouse-users')->assertForbidden();
        $this->as($this->warehouseToken)->postJson('/api/v1/admin/warehouse-users', [
            'name' => 'X', 'username' => 'x_gudang', 'password' => 'InitialPass123!',
        ])->assertForbidden();

        // Nonaktif -> tidak bisa login; aktif lagi -> bisa; reset password mencabut sesi.
        $this->as($this->adminToken)->patchJson("/api/v1/admin/warehouse-users/{$id}/status", [
            'is_active' => false,
        ])->assertOk()->assertJsonPath('data.user.is_active', false);

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/mobile/login', [
            'username' => 'budi_gudang', 'password' => 'InitialPass123!',
        ])->assertStatus(401);

        $this->as($this->adminToken)->patchJson("/api/v1/admin/warehouse-users/{$id}/status", [
            'is_active' => true,
        ])->assertOk();

        $this->app['auth']->forgetGuards();
        $login = $this->postJson('/api/v1/auth/mobile/login', [
            'username' => 'budi_gudang', 'password' => 'InitialPass123!',
        ])->assertOk()->assertJsonPath('data.user.role', 'warehouse');
        $budiToken = (string) $login->json('data.token');

        $this->as($this->adminToken)->postJson("/api/v1/admin/warehouse-users/{$id}/reset-password", [
            'password' => 'NewStrongPass123!',
        ])->assertOk();

        $this->as($budiToken)->getJson('/api/v1/auth/me')->assertStatus(401);

        $this->assertTrue(AuditLog::query()->where('action', 'warehouse.created')->exists());
        $this->assertTrue(AuditLog::query()->where('action', 'warehouse.password_reset')->exists());
    }

    public function test_warehouse_login_is_locked_to_one_device_like_sales(): void
    {
        // Token dari setUp dianggap sesi perangkat pertama.
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/mobile/login', [
            'username' => 'gudang_satu', 'password' => 'password',
        ])->assertStatus(409)
            ->assertJsonPath('error.code', 'ACCOUNT_ALREADY_LOGGED_IN');

        // Logout perangkat pertama membebaskan kunci.
        $this->as($this->warehouseToken)->postJson('/api/v1/auth/logout')->assertOk();

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/mobile/login', [
            'username' => 'gudang_satu', 'password' => 'password',
        ])->assertOk()->assertJsonPath('data.user.role', 'warehouse');
    }

    public function test_warehouse_cannot_access_sales_admin_or_price_endpoints(): void
    {
        $product = $this->makeProduct($this->storeA, 'WH-001');

        foreach ([
            ['GET', '/api/v1/products'],
            ['GET', "/api/v1/products/{$product->id}"],
            ['GET', '/api/v1/inventory/products'],
            ['GET', '/api/v1/orders'],
            ['GET', '/api/v1/customers'],
            ['GET', '/api/v1/sales'],
            ['GET', '/api/v1/returns'],
            ['GET', '/api/v1/admin/reports/summary'],
            ['GET', '/api/v1/admin/sales'],
            ['GET', '/api/v1/admin/inventory/movements'],
            ['GET', '/api/v1/recovery/operations'],
        ] as [$method, $uri]) {
            $this->as($this->warehouseToken)->json($method, $uri)
                ->assertForbidden();
        }

        $this->as($this->warehouseToken)->postJson('/api/v1/admin/products', [
            'item_code' => 'WH-002', 'name' => 'Baru', 'pieces_per_box' => 12,
            'selling_price_piece' => '1000', 'selling_price_box' => '11000',
        ])->assertForbidden();
        $this->as($this->warehouseToken)->patchJson("/api/v1/admin/products/{$product->id}", [
            'version' => 1, 'name' => 'Diganti',
        ])->assertForbidden();
        $this->as($this->warehouseToken)->patchJson("/api/v1/admin/products/{$product->id}/status", [
            'version' => 1, 'is_active' => false,
        ])->assertForbidden();
        $this->as($this->warehouseToken)->deleteJson("/api/v1/admin/products/{$product->id}", [
            'version' => 1,
        ])->assertForbidden();
        $this->as($this->warehouseToken)->patchJson("/api/v1/admin/products/{$product->id}/cost", [
            'version' => 1, 'latest_cost_piece' => '1',
        ])->assertForbidden();
        $this->as($this->warehouseToken)->postJson('/api/v1/orders', [
            'idempotency_key' => (string) Str::uuid(),
        ])->assertForbidden();
        $this->as($this->warehouseToken)->postJson('/api/v1/admin/inventory/operations/adjust', [
            'idempotency_key' => (string) Str::uuid(),
            'product_id' => $product->id,
            'stock_bucket' => 'sellable',
            'counted_physical_qty' => 1,
            'expected_version' => 1,
            'expected_system_balance' => 100,
            'reason' => 'Coba jalur admin',
        ])->assertForbidden();

        // Daftar barang gudang: qty saja, tanpa harga/modal.
        $list = $this->as($this->warehouseToken)->getJson('/api/v1/warehouse/products')->assertOk();
        $item = $list->json('data.items.0');
        $this->assertSame(100, $item['sellable_stock']);
        $this->assertArrayNotHasKey('selling_price_piece', $item);
        $this->assertArrayNotHasKey('selling_price_box', $item);
        $this->assertArrayNotHasKey('latest_cost_piece', $item);

        // Sales/admin tidak memakai endpoint barang gudang.
        $this->as($this->salesToken)->getJson('/api/v1/warehouse/products')->assertForbidden();
        $this->as($this->adminToken)->getJson('/api/v1/warehouse/products')->assertForbidden();
    }

    public function test_warehouse_adjusts_qty_only_with_reason_and_audit(): void
    {
        $product = $this->makeProduct($this->storeA, 'WH-ADJ', sellable: 100, reserved: 30);
        $key = (string) Str::uuid();

        // Field selain qty ditolak eksplisit.
        $this->as($this->warehouseToken)->postJson("/api/v1/warehouse/products/{$product->id}/adjust-qty", [
            'idempotency_key' => (string) Str::uuid(),
            'counted_physical_qty' => 90,
            'expected_version' => 1,
            'expected_system_balance' => 100,
            'reason' => 'Hitung fisik',
            'selling_price_piece' => '1',
        ])->assertStatus(422);

        // Alasan wajib.
        $this->as($this->warehouseToken)->postJson("/api/v1/warehouse/products/{$product->id}/adjust-qty", [
            'idempotency_key' => (string) Str::uuid(),
            'counted_physical_qty' => 90,
            'expected_version' => 1,
            'expected_system_balance' => 100,
        ])->assertStatus(422);

        // Tidak boleh di bawah reservasi.
        $this->as($this->warehouseToken)->postJson("/api/v1/warehouse/products/{$product->id}/adjust-qty", [
            'idempotency_key' => (string) Str::uuid(),
            'counted_physical_qty' => 20,
            'expected_version' => 1,
            'expected_system_balance' => 100,
            'reason' => 'Hitung fisik gudang',
        ])->assertStatus(422)
            ->assertJsonPath('error.code', 'ADJUSTMENT_BELOW_RESERVED_STOCK');

        $payload = [
            'idempotency_key' => $key,
            'counted_physical_qty' => 90,
            'expected_version' => 1,
            'expected_system_balance' => 100,
            'reason' => 'Hitung fisik gudang, selisih 10 pcs',
        ];
        $this->as($this->warehouseToken)->postJson("/api/v1/warehouse/products/{$product->id}/adjust-qty", $payload)
            ->assertCreated()
            ->assertJsonPath('data.product.sellable_stock', 90)
            ->assertJsonMissingPath('data.product.selling_price_piece');

        $fresh = Product::withoutGlobalScopes()->findOrFail($product->id);
        $this->assertSame(90, (int) $fresh->sellable_stock);
        $this->assertSame('Barang WH-ADJ', $fresh->name);
        $this->assertTrue(StockOperation::query()
            ->where('actor_id', $this->warehouse->id)
            ->where('operation_type', StockOperation::TYPE_STOCK_ADJUSTMENT)
            ->exists());
        $this->assertTrue(StockMovement::query()
            ->where('actor_id', $this->warehouse->id)
            ->where('quantity_delta', -10)
            ->exists());
        $this->assertTrue(AuditLog::query()
            ->where('actor_id', $this->warehouse->id)
            ->where('action', 'stock_operation.stock_adjustment')
            ->exists());
        $this->assertTrue(AppNotification::withoutGlobalScopes()
            ->where('user_id', $this->admin->id)
            ->where('type', 'warehouse_stock.adjusted')
            ->exists());

        // Replay idempoten tidak mengubah stok dua kali.
        $this->as($this->warehouseToken)->postJson("/api/v1/warehouse/products/{$product->id}/adjust-qty", $payload)
            ->assertOk()->assertJsonPath('data.idempotent_replay', true);
        $this->assertSame(90, (int) Product::withoutGlobalScopes()->findOrFail($product->id)->sellable_stock);

        // Snapshot basi ditolak.
        $this->as($this->warehouseToken)->postJson("/api/v1/warehouse/products/{$product->id}/adjust-qty", [
            'idempotency_key' => (string) Str::uuid(),
            'counted_physical_qty' => 80,
            'expected_version' => 1,
            'expected_system_balance' => 100,
            'reason' => 'Hitung ulang',
        ])->assertStatus(409);

        // Barang toko lain tidak ditemukan.
        $productB = $this->makeProduct($this->storeB, 'WH-B01');
        $this->as($this->warehouseToken)->getJson("/api/v1/warehouse/products/{$productB->id}")
            ->assertNotFound();
        $this->as($this->warehouseToken)->postJson("/api/v1/warehouse/products/{$productB->id}/adjust-qty", [
            'idempotency_key' => (string) Str::uuid(),
            'counted_physical_qty' => 1,
            'expected_version' => 1,
            'expected_system_balance' => 100,
            'reason' => 'Lintas toko',
        ])->assertNotFound();
    }

    public function test_checklist_flow_confirmed_and_finalized_only(): void
    {
        $p1 = $this->makeProduct($this->storeA, 'WH-C01');
        $p2 = $this->makeProduct($this->storeA, 'WH-C02');

        $draft = $this->makeOrder($this->storeA, $this->sales, Order::STATUS_DRAFT, [[$p1, 1, 'box']]);
        $cancelled = $this->makeOrder($this->storeA, $this->sales, Order::STATUS_CANCELLED, [[$p1, 1, 'box']]);
        $confirmed = $this->makeOrder($this->storeA, $this->sales, Order::STATUS_CONFIRMED, [
            [$p1, 2, 'box'],
            [$p2, 5, 'pcs'],
        ]);
        $finalized = $this->makeOrder($this->storeA, $this->sales, Order::STATUS_FINALIZED, [[$p2, 1, 'box']]);

        $list = $this->as($this->warehouseToken)->getJson('/api/v1/warehouse/checklists')->assertOk();
        $orderIds = collect($list->json('data.items'))->pluck('order_id')->all();
        $this->assertSame([$confirmed->id, $finalized->id], $orderIds);
        $this->assertArrayNotHasKey('total_amount', $list->json('data.items.0'));

        $this->as($this->warehouseToken)->getJson("/api/v1/warehouse/checklists/{$draft->id}")
            ->assertStatus(422)->assertJsonPath('error.code', 'ORDER_NOT_ELIGIBLE');
        $this->as($this->warehouseToken)->getJson("/api/v1/warehouse/checklists/{$cancelled->id}")
            ->assertStatus(422);

        // Sales tidak bisa melihat checklist; admin bisa melihat tapi tidak mencentang.
        $this->as($this->salesToken)->getJson('/api/v1/warehouse/checklists')->assertForbidden();
        $detail = $this->as($this->warehouseToken)
            ->getJson("/api/v1/warehouse/checklists/{$confirmed->id}")
            ->assertOk()
            ->assertJsonPath('data.checklist_detail.checklist.status', 'pending')
            ->assertJsonPath('data.checklist_detail.checklist.total_items', 2)
            ->assertJsonPath('data.checklist_detail.items.0.total_pieces', 24);
        $item1 = (int) $detail->json('data.checklist_detail.items.0.id');
        $item2 = (int) $detail->json('data.checklist_detail.items.1.id');
        $this->assertArrayNotHasKey('unit_price_snapshot', $detail->json('data.checklist_detail.items.0'));

        $this->as($this->adminToken)->getJson("/api/v1/warehouse/checklists/{$confirmed->id}")->assertOk();
        $this->as($this->adminToken)->patchJson("/api/v1/warehouse/checklists/{$confirmed->id}/items/{$item1}", [
            'is_checked' => true,
        ])->assertForbidden();

        // Selesai sebelum semua tercentang ditolak.
        $this->as($this->warehouseToken)->postJson("/api/v1/warehouse/checklists/{$confirmed->id}/complete")
            ->assertStatus(422)->assertJsonPath('error.code', 'CHECKLIST_INCOMPLETE');

        $this->as($this->warehouseToken)->patchJson("/api/v1/warehouse/checklists/{$confirmed->id}/items/{$item1}", [
            'is_checked' => true,
        ])->assertOk()
            ->assertJsonPath('data.checklist_detail.checklist.status', 'in_progress')
            ->assertJsonPath('data.checklist_detail.checklist.checked_items', 1)
            ->assertJsonPath('data.checklist_detail.items.0.checked_by.id', $this->warehouse->id);

        // Centang ulang nilai sama = idempoten, audit tidak dobel.
        $auditCount = AuditLog::query()->where('action', 'warehouse_checklist.item_checked')->count();
        $this->as($this->warehouseToken)->patchJson("/api/v1/warehouse/checklists/{$confirmed->id}/items/{$item1}", [
            'is_checked' => true,
        ])->assertOk()->assertJsonPath('data.idempotent_replay', true);
        $this->assertSame($auditCount, AuditLog::query()->where('action', 'warehouse_checklist.item_checked')->count());

        $this->as($this->warehouseToken)->patchJson("/api/v1/warehouse/checklists/{$confirmed->id}/items/{$item2}", [
            'is_checked' => true,
        ])->assertOk();

        $this->as($this->warehouseToken)->postJson("/api/v1/warehouse/checklists/{$confirmed->id}/complete")
            ->assertOk()
            ->assertJsonPath('data.checklist_detail.checklist.status', 'completed')
            ->assertJsonPath('data.checklist_detail.checklist.completed_by.id', $this->warehouse->id);

        // Idempoten + terkunci setelah selesai.
        $this->as($this->warehouseToken)->postJson("/api/v1/warehouse/checklists/{$confirmed->id}/complete")
            ->assertOk()->assertJsonPath('data.idempotent_replay', true);
        $this->as($this->warehouseToken)->patchJson("/api/v1/warehouse/checklists/{$confirmed->id}/items/{$item1}", [
            'is_checked' => false,
        ])->assertStatus(422)->assertJsonPath('error.code', 'CHECKLIST_COMPLETED');

        // Notifikasi selesai ke admin + sales pemilik, tepat satu per penerima.
        $this->assertSame(1, AppNotification::withoutGlobalScopes()
            ->where('user_id', $this->admin->id)->where('type', 'warehouse_checklist.completed')->count());
        $this->assertSame(1, AppNotification::withoutGlobalScopes()
            ->where('user_id', $this->sales->id)->where('type', 'warehouse_checklist.completed')->count());

        // Hilang dari daftar pending, muncul di completed.
        $pending = $this->as($this->warehouseToken)->getJson('/api/v1/warehouse/checklists')->assertOk();
        $this->assertSame([$finalized->id], collect($pending->json('data.items'))->pluck('order_id')->all());
        $completed = $this->as($this->adminToken)
            ->getJson('/api/v1/warehouse/checklists?status=completed')->assertOk();
        $this->assertSame([$confirmed->id], collect($completed->json('data.items'))->pluck('order_id')->all());

        // Buka lagi lalu batalkan centang.
        $this->as($this->warehouseToken)->postJson("/api/v1/warehouse/checklists/{$confirmed->id}/reopen")
            ->assertOk()->assertJsonPath('data.checklist_detail.checklist.status', 'in_progress');
        $this->as($this->warehouseToken)->patchJson("/api/v1/warehouse/checklists/{$confirmed->id}/items/{$item2}", [
            'is_checked' => false,
        ])->assertOk()->assertJsonPath('data.checklist_detail.items.1.checked_by', null);
    }

    public function test_checklist_isolated_per_store_and_revision_resets_changed_item(): void
    {
        $p1 = $this->makeProduct($this->storeA, 'WH-R01');
        $order = $this->makeOrder($this->storeA, $this->sales, Order::STATUS_CONFIRMED, [[$p1, 2, 'box']]);

        $warehouseB = User::factory()->warehouse()->inStore($this->storeB)->create();
        $tokenB = $warehouseB->createToken('b')->plainTextToken;
        $this->as($tokenB)->getJson("/api/v1/warehouse/checklists/{$order->id}")->assertNotFound();
        $listB = $this->as($tokenB)->getJson('/api/v1/warehouse/checklists')->assertOk();
        $this->assertSame([], $listB->json('data.items'));

        $detail = $this->as($this->warehouseToken)->getJson("/api/v1/warehouse/checklists/{$order->id}")->assertOk();
        $itemId = (int) $detail->json('data.checklist_detail.items.0.id');
        $this->as($this->warehouseToken)->patchJson("/api/v1/warehouse/checklists/{$order->id}/items/{$itemId}", [
            'is_checked' => true,
        ])->assertOk();
        $this->as($this->warehouseToken)->postJson("/api/v1/warehouse/checklists/{$order->id}/complete")->assertOk();
        $this->assertSame(
            WarehouseChecklist::STATUS_COMPLETED,
            WarehouseChecklist::withoutGlobalScopes()->where('order_id', $order->id)->value('status'),
        );

        // Simulasi revisi admin: baris order_items diganti qty baru.
        OrderItem::withoutGlobalScopes()->where('order_id', $order->id)->delete();
        OrderItem::withoutGlobalScopes()->create([
            'store_id' => $this->storeA->id,
            'order_id' => $order->id,
            'product_id' => $p1->id,
            'item_code_snapshot' => $p1->item_code,
            'product_name_snapshot' => $p1->name,
            'input_quantity' => 3,
            'input_unit' => 'box',
            'snapshot_pieces_per_box' => 12,
            'total_pieces' => 36,
            'unit_price_snapshot' => '110000',
            'line_total' => '330000',
        ]);

        $after = $this->as($this->warehouseToken)->getJson("/api/v1/warehouse/checklists/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.checklist_detail.checklist.status', 'pending')
            ->assertJsonPath('data.checklist_detail.items.0.input_quantity', 3)
            ->assertJsonPath('data.checklist_detail.items.0.is_checked', false);
        $this->assertNull($after->json('data.checklist_detail.checklist.completed_at'));
        $this->assertTrue(AuditLog::query()
            ->where('action', 'warehouse_checklist.reopened_by_revision')->exists());
    }

    public function test_delete_warehouse_with_history_deactivates_without_history_deletes(): void
    {
        $product = $this->makeProduct($this->storeA, 'WH-D01');
        $this->as($this->warehouseToken)->postJson("/api/v1/warehouse/products/{$product->id}/adjust-qty", [
            'idempotency_key' => (string) Str::uuid(),
            'counted_physical_qty' => 99,
            'expected_version' => 1,
            'expected_system_balance' => 100,
            'reason' => 'Koreksi hitung fisik',
        ])->assertCreated();

        $this->as($this->adminToken)->deleteJson("/api/v1/admin/warehouse-users/{$this->warehouse->id}")
            ->assertOk()
            ->assertJsonPath('data.result', 'deactivated')
            ->assertJsonPath('data.has_history', true);
        $this->assertFalse((bool) User::query()->findOrFail($this->warehouse->id)->is_active);
        $this->as($this->warehouseToken)->getJson('/api/v1/auth/me')->assertStatus(401);

        $fresh = User::factory()->warehouse()->inStore($this->storeA)->create();
        $this->as($this->adminToken)->deleteJson("/api/v1/admin/warehouse-users/{$fresh->id}")
            ->assertOk()->assertJsonPath('data.result', 'deleted');
        $this->assertNull(User::query()->find($fresh->id));
    }

    public function test_order_confirmation_notifies_warehouse_users(): void
    {
        $product = $this->makeProduct($this->storeA, 'WH-N01', sellable: 100);

        $draft = $this->as($this->salesToken)->postJson('/api/v1/orders', [
            'idempotency_key' => (string) Str::uuid(),
            'customer_name' => 'Pelanggan Notif',
            'items' => [[
                'product_id' => $product->id,
                'input_quantity' => 1,
                'input_unit' => 'box',
            ]],
        ])->assertCreated();
        $orderId = (int) $draft->json('data.order.id');
        $version = (int) $draft->json('data.order.version');

        $this->as($this->salesToken)->postJson("/api/v1/orders/{$orderId}/confirm", [
            'idempotency_key' => (string) Str::uuid(),
            'version' => $version,
        ])->assertOk();

        $notification = AppNotification::withoutGlobalScopes()
            ->where('user_id', $this->warehouse->id)
            ->where('type', 'warehouse_checklist.ready')
            ->first();
        $this->assertNotNull($notification);
        $this->assertSame("/gudang/checklist/{$orderId}", $notification->target_path);
        $this->assertStringNotContainsString('Rp', $notification->body);
    }
}
