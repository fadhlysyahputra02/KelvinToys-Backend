<?php

namespace Tests\Feature\Api\V1;

use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\StockLocation;
use App\Models\Store;
use App\Models\User;
use App\Models\UserAccess;
use App\Models\WarehouseChecklist;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Role gudang lama (warehouse) dihapus: checklist lokasi store
 * menjadi pekerjaan admin utama, gudang luar pekerjaan admin_gudang
 * yang ditugaskan, dan endpoint/otorisasi warehouse lama ditolak.
 */
class AdminChecklistRoleTest extends TestCase
{
    use RefreshDatabase;

    private Store $storeA;

    private Store $storeB;

    private User $admin;

    private User $sales;

    private User $adminGudang;

    private StockLocation $external;

    private string $adminToken;

    private string $salesToken;

    private string $adminGudangToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->storeA = Store::query()->orderBy('id')->firstOrFail();
        $this->storeB = Store::query()->create(['name' => 'Toko B', 'is_active' => true]);
        $this->external = StockLocation::withoutGlobalScopes()->create([
            'store_id' => $this->storeA->id,
            'type' => StockLocation::TYPE_EXTERNAL,
            'name' => 'Gudang Luar A',
            'is_active' => true,
        ]);

        $this->admin = User::factory()->administrator()->inStore($this->storeA)->create();
        $this->sales = User::factory()->sales()->inStore($this->storeA)->create();
        $this->adminGudang = User::factory()->adminGudang($this->external->id)
            ->inStore($this->storeA)->create(['username' => 'admin_gudang_satu']);

        $this->adminToken = $this->admin->createToken('admin')->plainTextToken;
        $this->salesToken = $this->sales->createToken('sales')->plainTextToken;
        $this->adminGudangToken = $this->adminGudang->createToken('gudang')->plainTextToken;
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
     * @param  list<array{0: Product, 1: int, 2: string}>  $lines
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

    public function test_legacy_warehouse_endpoints_and_access_are_rejected(): void
    {
        // Akun role/access warehouse yang dibuat manual (belum
        // terkonversi migrasi) tidak punya akses apa pun.
        $legacy = User::factory()->inStore($this->storeA)->create([
            'username' => 'gudang_lama',
            'role' => 'warehouse',
        ]);
        UserAccess::query()->create(['user_id' => $legacy->id, 'access' => 'warehouse']);
        $legacyToken = $legacy->createToken('legacy')->plainTextToken;

        $this->assertSame([], $legacy->fresh()->accessList());
        $this->as($legacyToken)->getJson('/api/v1/checklists')->assertForbidden();
        $this->as($legacyToken)->getJson('/api/v1/warehouse/checklists')->assertForbidden();
        $this->as($legacyToken)->getJson('/api/v1/admin-gudang/products')->assertForbidden();
        $this->as($legacyToken)->getJson('/api/v1/warehouse/products')
            ->assertStatus(410)->assertJsonPath('error.code', 'ROLE_WAREHOUSE_REMOVED');
        $this->as($this->adminToken)->getJson('/api/v1/admin/warehouse-users')
            ->assertStatus(410)->assertJsonPath('error.code', 'ROLE_WAREHOUSE_REMOVED');
        $this->as($this->adminToken)->postJson('/api/v1/admin/warehouse-users', [
            'name' => 'X', 'username' => 'x_gudang', 'password' => 'InitialPass123!',
        ])->assertStatus(410);

        // Checklist akses karyawan hanya Sales dan Admin Gudang.
        $this->as($this->adminToken)->postJson('/api/v1/admin/employees', [
            'name' => 'Gudang Lama',
            'username' => 'gudang_lama_baru',
            'password' => 'InitialPass123!',
            'accesses' => ['warehouse'],
        ])->assertStatus(422);
        $this->as($this->adminToken)->getJson('/api/v1/admin/employees?access=warehouse')
            ->assertStatus(422);
    }

    public function test_admin_gudang_login_is_locked_to_one_device_like_sales(): void
    {
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/mobile/login', [
            'username' => 'admin_gudang_satu', 'password' => 'password',
        ])->assertStatus(409)
            ->assertJsonPath('error.code', 'ACCOUNT_ALREADY_LOGGED_IN');

        $this->as($this->adminGudangToken)->postJson('/api/v1/auth/logout')->assertOk();

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/mobile/login', [
            'username' => 'admin_gudang_satu', 'password' => 'password',
        ])->assertOk()
            ->assertJsonPath('data.user.role', 'admin_gudang')
            ->assertJsonPath('data.user.accesses', ['admin_gudang'])
            ->assertJsonPath('data.user.stock_location_id', $this->external->id)
            ->assertJsonPath('data.user.admin_gudang_unbound', false);
    }

    public function test_unbound_admin_gudang_cannot_checklist_or_stock_until_assigned(): void
    {
        $unbound = User::factory()->adminGudang(null)->inStore($this->storeA)->create([
            'username' => 'gudang_belum_terikat',
        ]);
        $token = $unbound->createToken('unbound')->plainTextToken;

        $this->as($token)->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.admin_gudang_unbound', true)
            ->assertJsonPath('data.user.stock_location_id', null);
        $this->as($token)->getJson('/api/v1/checklists')
            ->assertForbidden()->assertJsonPath('error.code', 'ADMIN_GUDANG_LOCATION_REQUIRED');
        $this->as($token)->getJson('/api/v1/admin-gudang/products')
            ->assertForbidden()->assertJsonPath('error.code', 'ADMIN_GUDANG_LOCATION_REQUIRED');
        $this->as($token)->getJson('/api/v1/admin-gudang/stock-movements')
            ->assertForbidden()->assertJsonPath('error.code', 'ADMIN_GUDANG_LOCATION_REQUIRED');

        // Admin utama menugaskan gudang luar; setelah itu bisa.
        $this->as($this->adminToken)->patchJson("/api/v1/admin/employees/{$unbound->id}", [
            'stock_location_id' => $this->external->id,
        ])->assertOk()
            ->assertJsonPath('data.user.stock_location_id', $this->external->id)
            ->assertJsonPath('data.user.admin_gudang_unbound', false);

        $this->as($token)->getJson('/api/v1/checklists')->assertOk();
        $this->as($token)->getJson('/api/v1/admin-gudang/products')->assertOk();
    }

    public function test_admin_checklists_store_location_and_admin_gudang_cannot(): void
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

        // Pesanan manual tanpa alokasi = lokasi store = pekerjaan
        // admin utama; admin_gudang gudang luar tidak melihatnya.
        $list = $this->as($this->adminToken)->getJson('/api/v1/checklists')->assertOk();
        $orderIds = collect($list->json('data.items'))->pluck('order_id')->all();
        $this->assertSame([$confirmed->id, $finalized->id], $orderIds);
        $this->assertArrayNotHasKey('total_amount', $list->json('data.items.0'));
        $this->as($this->adminGudangToken)->getJson('/api/v1/checklists')
            ->assertOk()->assertJsonPath('data.items', []);
        $this->as($this->adminGudangToken)->getJson("/api/v1/checklists/{$confirmed->id}")
            ->assertNotFound();

        $this->as($this->adminToken)->getJson("/api/v1/checklists/{$draft->id}")
            ->assertStatus(422)->assertJsonPath('error.code', 'ORDER_NOT_ELIGIBLE');
        $this->as($this->adminToken)->getJson("/api/v1/checklists/{$cancelled->id}")
            ->assertStatus(422);
        $this->as($this->salesToken)->getJson('/api/v1/checklists')->assertForbidden();

        $detail = $this->as($this->adminToken)
            ->getJson("/api/v1/checklists/{$confirmed->id}")
            ->assertOk()
            ->assertJsonPath('data.checklist_detail.checklist.status', 'pending')
            ->assertJsonPath('data.checklist_detail.checklist.total_items', 2)
            ->assertJsonPath('data.checklist_detail.groups.0.checklist.can_mutate', true)
            ->assertJsonPath('data.checklist_detail.groups.0.checklist.stock_deducted', false)
            ->assertJsonPath('data.checklist_detail.items.0.total_pieces', 24);
        $item1 = (int) $detail->json('data.checklist_detail.items.0.id');
        $item2 = (int) $detail->json('data.checklist_detail.items.1.id');
        $this->assertArrayNotHasKey('unit_price_snapshot', $detail->json('data.checklist_detail.items.0'));

        // Admin_gudang tidak bisa mencentang item lokasi store.
        $this->as($this->adminGudangToken)->patchJson("/api/v1/checklists/{$confirmed->id}/items/{$item1}", [
            'is_checked' => true,
        ])->assertNotFound();

        $this->as($this->adminToken)->postJson("/api/v1/checklists/{$confirmed->id}/complete")
            ->assertStatus(422)->assertJsonPath('error.code', 'CHECKLIST_INCOMPLETE');

        $this->as($this->adminToken)->patchJson("/api/v1/checklists/{$confirmed->id}/items/{$item1}", [
            'is_checked' => true,
        ])->assertOk()
            ->assertJsonPath('data.checklist_detail.checklist.status', 'in_progress')
            ->assertJsonPath('data.checklist_detail.checklist.checked_items', 1)
            ->assertJsonPath('data.checklist_detail.items.0.checked_by.id', $this->admin->id);

        $auditCount = AuditLog::query()->where('action', 'warehouse_checklist.item_checked')->count();
        $this->as($this->adminToken)->patchJson("/api/v1/checklists/{$confirmed->id}/items/{$item1}", [
            'is_checked' => true,
        ])->assertOk()->assertJsonPath('data.idempotent_replay', true);
        $this->assertSame($auditCount, AuditLog::query()->where('action', 'warehouse_checklist.item_checked')->count());

        $this->as($this->adminToken)->patchJson("/api/v1/checklists/{$confirmed->id}/items/{$item2}", [
            'is_checked' => true,
        ])->assertOk();

        $this->as($this->adminToken)->postJson("/api/v1/checklists/{$confirmed->id}/complete")
            ->assertOk()
            ->assertJsonPath('data.checklist_detail.checklist.status', 'completed')
            ->assertJsonPath('data.checklist_detail.checklist.completed_by.id', $this->admin->id)
            ->assertJsonPath('data.checklist_detail.checklist.stock_deducted', true);

        $this->as($this->adminToken)->postJson("/api/v1/checklists/{$confirmed->id}/complete")
            ->assertOk()->assertJsonPath('data.idempotent_replay', true);
        $this->as($this->adminToken)->patchJson("/api/v1/checklists/{$confirmed->id}/items/{$item1}", [
            'is_checked' => false,
        ])->assertStatus(422)->assertJsonPath('error.code', 'CHECKLIST_COMPLETED');

        // Sales pemilik dinotifikasi; admin pelaku tidak menotifikasi diri.
        $this->assertSame(1, AppNotification::withoutGlobalScopes()
            ->where('user_id', $this->sales->id)->where('type', 'warehouse_checklist.completed')->count());

        $pending = $this->as($this->adminToken)->getJson('/api/v1/checklists')->assertOk();
        $this->assertSame([$finalized->id], collect($pending->json('data.items'))->pluck('order_id')->all());
        $completed = $this->as($this->adminToken)
            ->getJson('/api/v1/checklists?status=completed')->assertOk();
        $this->assertSame([$confirmed->id], collect($completed->json('data.items'))->pluck('order_id')->all());

        // Alias lama tetap jalan dengan otorisasi baru.
        $this->as($this->adminToken)->postJson("/api/v1/warehouse/checklists/{$confirmed->id}/reopen")
            ->assertOk()->assertJsonPath('data.checklist_detail.checklist.status', 'in_progress');
        $this->as($this->adminToken)->patchJson("/api/v1/checklists/{$confirmed->id}/items/{$item2}", [
            'is_checked' => false,
        ])->assertOk()->assertJsonPath('data.checklist_detail.items.1.checked_by', null);
    }

    public function test_checklist_isolated_per_store_and_revision_resets_changed_item(): void
    {
        $p1 = $this->makeProduct($this->storeA, 'WH-R01');
        $order = $this->makeOrder($this->storeA, $this->sales, Order::STATUS_CONFIRMED, [[$p1, 2, 'box']]);

        $adminB = User::factory()->administrator()->inStore($this->storeB)->create();
        $tokenB = $adminB->createToken('b')->plainTextToken;
        $this->as($tokenB)->getJson("/api/v1/checklists/{$order->id}")->assertNotFound();
        $listB = $this->as($tokenB)->getJson('/api/v1/checklists')->assertOk();
        $this->assertSame([], $listB->json('data.items'));

        $detail = $this->as($this->adminToken)->getJson("/api/v1/checklists/{$order->id}")->assertOk();
        $itemId = (int) $detail->json('data.checklist_detail.items.0.id');
        $this->as($this->adminToken)->patchJson("/api/v1/checklists/{$order->id}/items/{$itemId}", [
            'is_checked' => true,
        ])->assertOk();
        $this->as($this->adminToken)->postJson("/api/v1/checklists/{$order->id}/complete")->assertOk();
        $this->assertSame(
            WarehouseChecklist::STATUS_COMPLETED,
            WarehouseChecklist::withoutGlobalScopes()->where('order_id', $order->id)->value('status'),
        );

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

        $after = $this->as($this->adminToken)->getJson("/api/v1/checklists/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.checklist_detail.checklist.status', 'pending')
            ->assertJsonPath('data.checklist_detail.items.0.input_quantity', 3)
            ->assertJsonPath('data.checklist_detail.items.0.is_checked', false);
        $this->assertNull($after->json('data.checklist_detail.checklist.completed_at'));
        $this->assertTrue(AuditLog::query()
            ->where('action', 'warehouse_checklist.reopened_by_revision')->exists());
    }

    public function test_order_confirmation_notifies_admin_for_store_location(): void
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

        // Alokasi lokasi store: admin utama yang diingatkan, bukan
        // admin_gudang gudang luar.
        $notification = AppNotification::withoutGlobalScopes()
            ->where('user_id', $this->admin->id)
            ->where('type', 'warehouse_checklist.ready')
            ->first();
        $this->assertNotNull($notification);
        $this->assertSame("/gudang/checklist/{$orderId}", $notification->target_path);
        $this->assertStringNotContainsString('Rp', $notification->body);
        $this->assertNull(AppNotification::withoutGlobalScopes()
            ->where('user_id', $this->adminGudang->id)
            ->where('type', 'warehouse_checklist.ready')
            ->first());
    }
}
