<?php

namespace Tests\Feature\Api\V1;

use App\Models\Product;
use App\Models\ProductStockLocation;
use App\Models\StockLocation;
use App\Models\Store;
use App\Models\User;
use App\Models\UserAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Akun karyawan multi-akses: satu akun memegang kombinasi akses
 * sales / warehouse / admin_gudang, dikelola admin utama lewat
 * /admin/employees. Endpoint lama sales/gudang tetap jalan.
 */
class EmployeeMultiAccessTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private User $admin;

    private User $sales;

    private User $warehouse;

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
        $this->warehouse = User::factory()->warehouse()->inStore($this->store)->create();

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
            ->assertCreated();

        return StockLocation::query()->findOrFail($response->json('data.stock_location.id'));
    }

    /**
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

    /**
     * Buat karyawan lewat endpoint baru; mengembalikan [user, token].
     *
     * @param  list<string>  $accesses
     * @return array{0: User, 1: string}
     */
    private function createEmployee(string $username, array $accesses, ?int $stockLocationId = null): array
    {
        $payload = [
            'name' => 'Karyawan '.$username,
            'username' => $username,
            'password' => 'InitialPass123!',
            'accesses' => $accesses,
        ];
        if ($stockLocationId !== null) {
            $payload['stock_location_id'] = $stockLocationId;
        }

        $response = $this->as($this->adminToken)
            ->postJson('/api/v1/admin/employees', $payload)
            ->assertCreated();

        $user = User::query()->findOrFail($response->json('data.user.id'));

        return [$user, $user->createToken('employee')->plainTextToken];
    }

    public function test_sales_warehouse_employee_uses_both_endpoints_with_sales_prices(): void
    {
        $external = $this->makeExternal('Gudang Belakang');
        $product = $this->makeProduct('MA-001', 10);

        // Urutan kiriman dibalik: payload tetap kanonis, role utama
        // sales, stock_location_id diabaikan karena tanpa admin_gudang.
        $created = $this->as($this->adminToken)
            ->postJson('/api/v1/admin/employees', [
                'name' => 'Sari Serbabisa',
                'username' => 'sari_serba',
                'password' => 'InitialPass123!',
                'accesses' => ['warehouse', 'sales'],
                'stock_location_id' => $external->id,
            ])
            ->assertCreated()
            ->assertJsonPath('data.user.role', 'sales')
            ->assertJsonPath('data.user.accesses', ['sales', 'warehouse'])
            ->assertJsonPath('data.user.stock_location_id', null);
        $employeeId = (int) $created->json('data.user.id');
        $this->assertSame(
            ['sales', 'warehouse'],
            UserAccess::query()->where('user_id', $employeeId)->orderBy('access')->pluck('access')->all(),
        );

        // Muncul di daftar karyawan dengan pagination pola lama.
        $list = $this->as($this->adminToken)
            ->getJson('/api/v1/admin/employees?search=sari_serba')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.accesses', ['sales', 'warehouse']);
        $this->assertArrayHasKey('per_page', $list->json('data.pagination'));

        // Login satu perangkat aturan lama tetap berlaku.
        $this->app['auth']->forgetGuards();
        $login = $this->postJson('/api/v1/auth/mobile/login', [
            'username' => 'sari_serba',
            'password' => 'InitialPass123!',
        ])->assertOk()
            ->assertJsonPath('data.user.role', 'sales')
            ->assertJsonPath('data.user.accesses', ['sales', 'warehouse']);
        $token = (string) $login->json('data.token');

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/mobile/login', [
            'username' => 'sari_serba',
            'password' => 'InitialPass123!',
        ])->assertStatus(409);

        // Endpoint sales: harga tampil (termasuk inventory).
        $this->as($token)->getJson('/api/v1/products')
            ->assertOk()
            ->assertJsonPath('data.items.0.item_code', $product->item_code)
            ->assertJsonPath('data.items.0.selling_price_piece', '10000.00');
        $this->as($token)->getJson("/api/v1/inventory/products/{$product->id}")
            ->assertOk()
            ->assertJsonPath('data.product.selling_price_piece', '10000.00');

        // Endpoint gudang lama: qty saja tanpa harga.
        $warehouseList = $this->as($token)->getJson('/api/v1/warehouse/products')->assertOk();
        $item = collect($warehouseList->json('data.items'))->firstWhere('item_code', $product->item_code);
        $this->assertNotNull($item);
        $this->assertArrayNotHasKey('selling_price_piece', $item);
        $this->assertArrayNotHasKey('latest_cost_piece', $item);

        // Bukan admin utama dan bukan admin_gudang.
        $this->as($token)->getJson('/api/v1/admin/employees')->assertForbidden();
        $this->as($token)->getJson('/api/v1/admin/reports/summary')->assertForbidden();
        $this->as($token)->getJson('/api/v1/admin-gudang/products')->assertForbidden();

        // Endpoint user lama mengenali akun multi-akses ini.
        $salesList = $this->as($this->adminToken)->getJson('/api/v1/admin/sales?search=sari_serba')
            ->assertOk()->assertJsonPath('data.pagination.total', 1);
        $this->assertSame(['sales', 'warehouse'], $salesList->json('data.items.0.accesses'));
        $this->as($this->adminToken)->getJson('/api/v1/admin/warehouse-users?search=sari_serba')
            ->assertOk()->assertJsonPath('data.pagination.total', 1);
        $this->as($this->adminToken)->getJson('/api/v1/admin/warehouse-users?role=warehouse&search=sari_serba')
            ->assertOk()->assertJsonPath('data.pagination.total', 1);
        $this->as($this->adminToken)->getJson('/api/v1/admin/warehouse-users?role=admin_gudang&search=sari_serba')
            ->assertOk()->assertJsonPath('data.pagination.total', 0);
    }

    public function test_sales_admin_gudang_employee_sales_prices_and_qty_only_own_warehouse(): void
    {
        $storeLocation = $this->storeLocation();
        $externalA = $this->makeExternal('Gudang A');
        $externalB = $this->makeExternal('Gudang B');

        $product = $this->makeProduct('MA-002', 15);
        $this->setLocationStock($product, [
            $storeLocation->id => 5,
            $externalA->id => 7,
            $externalB->id => 3,
        ]);

        [$employee, $token] = $this->createEmployee('bima_serba', ['admin_gudang', 'sales'], $externalA->id);
        $this->assertSame('sales', $employee->role);
        $this->assertSame(['sales', 'admin_gudang'], $employee->accessList());
        $this->assertSame($externalA->id, (int) $employee->stock_location_id);

        $this->as($token)->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.accesses', ['sales', 'admin_gudang'])
            ->assertJsonPath('data.user.stock_location_id', $externalA->id);

        // Sales: harga sesuai akses sales.
        $this->as($token)->getJson("/api/v1/products/{$product->id}")
            ->assertOk()
            ->assertJsonPath('data.product.selling_price_piece', '10000.00');

        // Admin_gudang: hanya gudang A, qty saja tanpa harga.
        $gudangList = $this->as($token)->getJson('/api/v1/admin-gudang/products')
            ->assertOk()
            ->assertJsonPath('data.stock_location.id', $externalA->id);
        $item = collect($gudangList->json('data.items'))->firstWhere('item_code', $product->item_code);
        $this->assertNotNull($item);
        $this->assertSame(7, $item['quantity_pieces']);
        $this->assertArrayNotHasKey('selling_price_piece', $item);
        $this->assertArrayNotHasKey('latest_cost_piece', $item);

        $this->as($token)
            ->patchJson("/api/v1/admin-gudang/products/{$product->id}", ['quantity_pieces' => 8])
            ->assertOk()
            ->assertJsonPath('data.product.quantity_pieces', 8)
            ->assertJsonMissingPath('data.product.selling_price_piece');

        // Tanpa akses warehouse: endpoint gudang lama ditolak.
        $this->as($token)->getJson('/api/v1/warehouse/products')->assertForbidden();
        $this->as($token)->getJson('/api/v1/admin/employees')->assertForbidden();
    }

    public function test_revoking_access_applies_next_request_keeping_other_access_and_session(): void
    {
        $this->makeProduct('MA-003', 10);
        [$employee, $token] = $this->createEmployee('citra_serba', ['sales', 'warehouse']);

        $this->as($token)->getJson('/api/v1/products')->assertOk();
        $this->as($token)->getJson('/api/v1/warehouse/products')->assertOk();

        // Cabut sales: request berikutnya ke endpoint sales 403,
        // gudang dan sesi yang sama tetap jalan.
        $this->as($this->adminToken)
            ->patchJson("/api/v1/admin/employees/{$employee->id}", ['accesses' => ['warehouse']])
            ->assertOk()
            ->assertJsonPath('data.user.role', 'warehouse')
            ->assertJsonPath('data.user.accesses', ['warehouse']);

        $this->as($token)->getJson('/api/v1/products')->assertForbidden();
        $this->as($token)->getJson('/api/v1/orders')->assertForbidden();
        $this->as($token)->getJson('/api/v1/warehouse/products')->assertOk();
        $this->as($token)->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.role', 'warehouse')
            ->assertJsonPath('data.user.accesses', ['warehouse']);

        // Akses kosong / administrator ditolak; duplikat didedupe.
        $this->as($this->adminToken)
            ->patchJson("/api/v1/admin/employees/{$employee->id}", ['accesses' => []])
            ->assertStatus(422);
        $this->as($this->adminToken)
            ->patchJson("/api/v1/admin/employees/{$employee->id}", ['accesses' => ['administrator']])
            ->assertStatus(422);
        $this->as($this->adminToken)
            ->patchJson("/api/v1/admin/employees/{$employee->id}", ['accesses' => ['sales', 'sales', 'warehouse']])
            ->assertOk()
            ->assertJsonPath('data.user.accesses', ['sales', 'warehouse']);
        $this->as($token)->getJson('/api/v1/products')->assertOk();

        // Nonaktifkan lewat PATCH: sesi dicabut, tidak bisa login.
        $this->as($this->adminToken)
            ->patchJson("/api/v1/admin/employees/{$employee->id}", ['is_active' => false])
            ->assertOk()->assertJsonPath('data.user.is_active', false);
        $this->as($token)->getJson('/api/v1/auth/me')->assertStatus(401);
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/mobile/login', [
            'username' => 'citra_serba', 'password' => 'InitialPass123!',
        ])->assertStatus(401);

        // Aktifkan lagi + reset password: token lama mati, login
        // password baru jalan dan akses utuh.
        $this->as($this->adminToken)
            ->patchJson("/api/v1/admin/employees/{$employee->id}", ['is_active' => true])
            ->assertOk();
        $this->app['auth']->forgetGuards();
        $login = $this->postJson('/api/v1/auth/mobile/login', [
            'username' => 'citra_serba', 'password' => 'InitialPass123!',
        ])->assertOk();
        $token2 = (string) $login->json('data.token');

        $this->as($this->adminToken)
            ->postJson("/api/v1/admin/employees/{$employee->id}/reset-password", [
                'password' => 'NewStrongPass123!',
            ])->assertOk();
        $this->as($token2)->getJson('/api/v1/auth/me')->assertStatus(401);

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/mobile/login', [
            'username' => 'citra_serba', 'password' => 'NewStrongPass123!',
        ])->assertOk()->assertJsonPath('data.user.accesses', ['sales', 'warehouse']);
    }

    public function test_admin_gudang_access_requires_own_active_external_location(): void
    {
        $storeLocation = $this->storeLocation();
        $external = $this->makeExternal('Gudang Belakang');
        $inactive = $this->makeExternal('Gudang Nonaktif');
        $this->as($this->adminToken)
            ->patchJson("/api/v1/admin/stock-locations/{$inactive->id}", ['is_active' => false])
            ->assertOk();

        $storeB = Store::query()->create(['name' => 'Toko B', 'is_active' => true]);
        $externalB = StockLocation::withoutGlobalScopes()->create([
            'store_id' => $storeB->id,
            'type' => StockLocation::TYPE_EXTERNAL,
            'name' => 'Gudang Toko B',
            'is_active' => true,
        ]);

        // Tanpa gudang luar.
        $this->as($this->adminToken)->postJson('/api/v1/admin/employees', [
            'name' => 'Tanpa Gudang', 'username' => 'tanpa_gudang2',
            'password' => 'InitialPass123!', 'accesses' => ['sales', 'admin_gudang'],
        ])->assertStatus(422)->assertJsonPath('error.code', 'STOCK_LOCATION_REQUIRED');

        // Lokasi store, gudang nonaktif, dan gudang toko lain.
        foreach ([$storeLocation->id, $inactive->id, $externalB->id] as $i => $locationId) {
            $this->as($this->adminToken)->postJson('/api/v1/admin/employees', [
                'name' => 'Salah Gudang', 'username' => 'salah_gudang_'.$i,
                'password' => 'InitialPass123!', 'accesses' => ['admin_gudang'],
                'stock_location_id' => $locationId,
            ])->assertStatus(422)->assertJsonPath('error.code', 'STOCK_LOCATION_INVALID');
        }

        // Tanpa admin_gudang, stock_location_id diabaikan jadi null.
        [$employee] = $this->createEmployee('dodi_sales', ['sales'], $external->id);
        $this->assertNull($employee->fresh()->stock_location_id);

        // Tambah admin_gudang tanpa gudang ditolak; dengan gudang ok.
        $this->as($this->adminToken)
            ->patchJson("/api/v1/admin/employees/{$employee->id}", ['accesses' => ['sales', 'admin_gudang']])
            ->assertStatus(422)->assertJsonPath('error.code', 'STOCK_LOCATION_REQUIRED');
        $this->as($this->adminToken)
            ->patchJson("/api/v1/admin/employees/{$employee->id}", [
                'accesses' => ['sales', 'admin_gudang'],
                'stock_location_id' => $external->id,
            ])->assertOk()
            ->assertJsonPath('data.user.stock_location_id', $external->id);

        // Cabut admin_gudang: lokasi ikut null meski dikirim lagi.
        $this->as($this->adminToken)
            ->patchJson("/api/v1/admin/employees/{$employee->id}", [
                'accesses' => ['sales'],
                'stock_location_id' => $external->id,
            ])->assertOk()
            ->assertJsonPath('data.user.accesses', ['sales'])
            ->assertJsonPath('data.user.stock_location_id', null);

        // Username unik; ganti username sendiri boleh.
        $this->as($this->adminToken)
            ->patchJson("/api/v1/admin/employees/{$employee->id}", ['username' => $this->sales->username])
            ->assertStatus(422);
        $this->as($this->adminToken)
            ->patchJson("/api/v1/admin/employees/{$employee->id}", [
                'name' => 'Dodi Baru', 'username' => 'dodi_baru',
            ])->assertOk()
            ->assertJsonPath('data.user.name', 'Dodi Baru')
            ->assertJsonPath('data.user.username', 'dodi_baru')
            ->assertJsonPath('data.user.accesses', ['sales']);
    }

    public function test_employee_store_isolation_and_administrator_not_manageable(): void
    {
        [$employeeA, $tokenA] = $this->createEmployee('eka_serba', ['sales', 'warehouse']);
        $this->makeProduct('MA-004', 10);
        $storeB = Store::query()->create(['name' => 'Toko B', 'is_active' => true]);
        $adminB = User::factory()->administrator()->inStore($storeB)->create();
        $employeeB = User::factory()->accesses(['sales', 'warehouse'])->inStore($storeB)->create();
        $productB = $this->makeProduct('MB-004', 10, $storeB);
        $tokenB = $adminB->createToken('b')->plainTextToken;

        // Daftar hanya karyawan store sendiri, tanpa administrator.
        $list = $this->as($this->adminToken)->getJson('/api/v1/admin/employees?per_page=100')->assertOk();
        $usernames = collect($list->json('data.items'))->pluck('username')->all();
        $this->assertContains('eka_serba', $usernames);
        $this->assertNotContains($employeeB->username, $usernames);
        $this->assertNotContains($this->admin->username, $usernames);
        $this->assertNotContains($adminB->username, $usernames);

        // Admin toko lain tidak bisa mengubah/menghapus/reset.
        $this->as($tokenB)->patchJson("/api/v1/admin/employees/{$employeeA->id}", ['name' => 'Bajakan'])
            ->assertNotFound();
        $this->as($tokenB)->deleteJson("/api/v1/admin/employees/{$employeeA->id}")->assertNotFound();
        $this->as($tokenB)->postJson("/api/v1/admin/employees/{$employeeA->id}/reset-password", [
            'password' => 'NewStrongPass123!',
        ])->assertNotFound();

        // Administrator (diri sendiri / toko lain) bukan karyawan.
        $this->as($this->adminToken)->patchJson("/api/v1/admin/employees/{$this->admin->id}", ['name' => 'X'])
            ->assertNotFound();
        $this->as($this->adminToken)->deleteJson("/api/v1/admin/employees/{$adminB->id}")->assertNotFound();

        // Data produk toko lain tidak terlihat dari akses mana pun.
        $this->as($tokenA)->getJson('/api/v1/products?search='.$productB->item_code)
            ->assertOk()->assertJsonPath('data.pagination.total', 0);
        $this->as($tokenA)->getJson('/api/v1/warehouse/products?search='.$productB->item_code)
            ->assertOk()->assertJsonPath('data.pagination.total', 0);
    }

    public function test_warehouse_admin_gudang_employee_checklist_both_locations(): void
    {
        $storeLocation = $this->storeLocation();
        $external = $this->makeExternal('Gudang Belakang');

        $product = $this->makeProduct('MA-005', 10);
        $this->setLocationStock($product, [$storeLocation->id => 5, $external->id => 5]);

        [, $token] = $this->createEmployee('fajar_gudang', ['warehouse', 'admin_gudang'], $external->id);

        // Pesanan sales terkonfirmasi: alokasi store 5 + luar 3.
        $draft = $this->as($this->salesToken)->postJson('/api/v1/orders', [
            'idempotency_key' => $this->key('draft'),
            'customer_name' => 'Pelanggan Uji',
            'items' => [['product_id' => $product->id, 'input_quantity' => 8, 'input_unit' => 'pcs']],
        ])->assertCreated();
        $orderId = (int) $draft->json('data.order.id');
        $this->as($this->salesToken)
            ->postJson("/api/v1/orders/{$orderId}/confirm", [
                'idempotency_key' => $this->key('confirm'),
                'version' => 1,
            ])->assertOk();

        // Kedua kelompok checklist terlihat dan bisa dicentang.
        $detail = $this->as($token)->getJson("/api/v1/warehouse/checklists/{$orderId}")
            ->assertOk()
            ->assertJsonCount(2, 'data.checklist_detail.groups')
            ->assertJsonPath('data.checklist_detail.groups.0.location.type', 'store')
            ->assertJsonPath('data.checklist_detail.groups.1.location.name', 'Gudang Belakang');

        foreach ([0, 1] as $groupIndex) {
            $itemId = (int) $detail->json("data.checklist_detail.groups.{$groupIndex}.items.0.id");
            $this->as($token)
                ->patchJson("/api/v1/warehouse/checklists/{$orderId}/items/{$itemId}", ['is_checked' => true])
                ->assertOk();
        }

        // Complete tanpa lokasi ambigu untuk akun dua lokasi gudang
        // (404); per lokasi eksplisit berhasil satu per satu.
        $this->as($token)->postJson("/api/v1/warehouse/checklists/{$orderId}/complete")
            ->assertNotFound();
        $this->as($token)->postJson("/api/v1/warehouse/checklists/{$orderId}/complete", [
            'stock_location_id' => $storeLocation->id,
        ])->assertOk()
            ->assertJsonPath('data.checklist_detail.groups.0.checklist.status', 'completed')
            ->assertJsonPath('data.checklist_detail.groups.1.checklist.status', 'in_progress');
        $this->as($token)->postJson("/api/v1/warehouse/checklists/{$orderId}/complete", [
            'stock_location_id' => $external->id,
        ])->assertOk()
            ->assertJsonPath('data.checklist_detail.groups.1.checklist.status', 'completed');

        // Tetap bukan sales: endpoint harga/order ditolak.
        $this->as($token)->getJson('/api/v1/products')->assertForbidden();
        $this->as($token)->getJson('/api/v1/orders')->assertForbidden();
    }

    public function test_delete_employee_without_history_deletes_with_history_deactivates(): void
    {
        $product = $this->makeProduct('MA-006', 10);

        // Tanpa riwayat: hapus permanen beserta pivot-nya.
        [$fresh] = $this->createEmployee('gita_baru', ['sales', 'warehouse']);
        $this->as($this->adminToken)->deleteJson("/api/v1/admin/employees/{$fresh->id}")
            ->assertOk()
            ->assertJsonPath('data.result', 'deleted')
            ->assertJsonPath('data.deleted', true)
            ->assertJsonPath('data.user.accesses', ['sales', 'warehouse']);
        $this->assertNull(User::query()->find($fresh->id));
        $this->assertSame(0, UserAccess::query()->where('user_id', $fresh->id)->count());

        // Berriwayat pesanan sales: hanya dinonaktifkan + sesi dicabut.
        [$busy, $busyToken] = $this->createEmployee('hadi_sibuk', ['sales', 'warehouse']);
        $this->as($busyToken)->postJson('/api/v1/orders', [
            'idempotency_key' => $this->key('draft-busy'),
            'customer_name' => 'Pelanggan Uji',
            'items' => [['product_id' => $product->id, 'input_quantity' => 1, 'input_unit' => 'pcs']],
        ])->assertCreated();

        $this->as($this->adminToken)->deleteJson("/api/v1/admin/employees/{$busy->id}")
            ->assertOk()
            ->assertJsonPath('data.result', 'deactivated')
            ->assertJsonPath('data.deleted', false)
            ->assertJsonPath('data.has_history', true)
            ->assertJsonPath('data.user.is_active', false)
            ->assertJsonPath('data.user.accesses', ['sales', 'warehouse']);
        $this->assertNotNull(User::query()->find($busy->id));
        $this->as($busyToken)->getJson('/api/v1/auth/me')->assertStatus(401);

        // Jalur hapus gudang lama pun tidak menghapus permanen akun
        // multi-akses yang riwayatnya dari akses sales.
        [$busy2, $busy2Token] = $this->createEmployee('ira_sibuk', ['sales', 'warehouse']);
        $this->as($busy2Token)->postJson('/api/v1/orders', [
            'idempotency_key' => $this->key('draft-busy2'),
            'customer_name' => 'Pelanggan Uji',
            'items' => [['product_id' => $product->id, 'input_quantity' => 1, 'input_unit' => 'pcs']],
        ])->assertCreated();
        $this->as($this->adminToken)->deleteJson("/api/v1/admin/warehouse-users/{$busy2->id}")
            ->assertOk()
            ->assertJsonPath('data.result', 'deactivated');
        $this->assertNotNull(User::query()->find($busy2->id));
    }

    public function test_legacy_single_role_endpoints_and_migration_backfill(): void
    {
        $external = $this->makeExternal('Gudang Belakang');
        $this->makeProduct('MA-007', 10);

        // Jalur lama sales: satu akses, payload accesses terisi.
        $salesCreated = $this->as($this->adminToken)->postJson('/api/v1/admin/sales', [
            'name' => 'Sales Lama', 'username' => 'sales_lama', 'password' => 'InitialPass123!',
        ])->assertCreated()
            ->assertJsonPath('data.user.role', 'sales')
            ->assertJsonPath('data.user.accesses', ['sales']);
        $legacySales = User::query()->findOrFail($salesCreated->json('data.user.id'));
        $this->as($legacySales->createToken('s')->plainTextToken)
            ->getJson('/api/v1/products')->assertOk();
        $this->as($legacySales->createToken('s2')->plainTextToken)
            ->getJson('/api/v1/warehouse/products')->assertForbidden();

        // Jalur lama gudang + admin_gudang.
        $warehouseCreated = $this->as($this->adminToken)->postJson('/api/v1/admin/warehouse-users', [
            'name' => 'Gudang Lama', 'username' => 'gudang_lama', 'password' => 'InitialPass123!',
        ])->assertCreated()
            ->assertJsonPath('data.user.role', 'warehouse')
            ->assertJsonPath('data.user.accesses', ['warehouse']);
        $legacyWarehouse = User::query()->findOrFail($warehouseCreated->json('data.user.id'));
        $warehouseToken = $legacyWarehouse->createToken('w')->plainTextToken;
        $warehouseList = $this->as($warehouseToken)->getJson('/api/v1/warehouse/products')->assertOk();
        $this->assertArrayNotHasKey('selling_price_piece', $warehouseList->json('data.items.0'));
        $this->as($warehouseToken)->getJson('/api/v1/products')->assertForbidden();

        $agCreated = $this->as($this->adminToken)->postJson('/api/v1/admin/warehouse-users', [
            'name' => 'AG Lama', 'username' => 'ag_lama', 'password' => 'InitialPass123!',
            'role' => 'admin_gudang', 'stock_location_id' => $external->id,
        ])->assertCreated()
            ->assertJsonPath('data.user.role', 'admin_gudang')
            ->assertJsonPath('data.user.accesses', ['admin_gudang']);
        $legacyAg = User::query()->findOrFail($agCreated->json('data.user.id'));
        $agToken = $legacyAg->createToken('ag')->plainTextToken;
        $this->as($agToken)->getJson('/api/v1/admin-gudang/products')->assertOk();
        $this->as($agToken)->getJson('/api/v1/products')->assertForbidden();
        $this->as($agToken)->getJson('/api/v1/warehouse/products')->assertForbidden();

        // Akun legacy tanpa pivot (belum ter-backfill) tetap dikenali
        // dari role tunggalnya dan bisa diubah lewat endpoint baru.
        $legacyWarehouse->accessRecords()->delete();
        $this->assertSame(['warehouse'], $legacyWarehouse->fresh()->accessList());
        $this->as($warehouseToken)->getJson('/api/v1/warehouse/products')->assertOk();
        $this->as($this->adminToken)
            ->patchJson("/api/v1/admin/employees/{$legacyWarehouse->id}", ['accesses' => ['warehouse', 'sales']])
            ->assertOk()->assertJsonPath('data.user.accesses', ['sales', 'warehouse']);

        // Migrasi pivot: backfill role tunggal lama, administrator
        // tidak masuk pivot.
        Schema::drop('user_accesses');
        $migration = require database_path('migrations/2026_12_28_210000_create_user_accesses_table.php');
        $migration->up();

        $this->assertTrue(Schema::hasTable('user_accesses'));
        $this->assertDatabaseHas('user_accesses', ['user_id' => $legacySales->id, 'access' => 'sales']);
        $this->assertDatabaseHas('user_accesses', ['user_id' => $legacyAg->id, 'access' => 'admin_gudang']);
        // Role utama gudang_lama kini sales (setelah PATCH di atas),
        // jadi backfill-nya satu baris sales.
        $this->assertDatabaseHas('user_accesses', ['user_id' => $legacyWarehouse->id, 'access' => 'sales']);
        $this->assertDatabaseMissing('user_accesses', ['user_id' => $this->admin->id]);

        $migration->down();
        $this->assertFalse(Schema::hasTable('user_accesses'));
        $migration->up();
        $this->assertTrue(Schema::hasTable('user_accesses'));
    }
}
