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
 * sales dan/atau admin_gudang, dikelola admin utama lewat
 * /admin/employees. Role gudang lama (warehouse) sudah dihapus dan
 * endpoint lamanya ditolak 410.
 */
class EmployeeMultiAccessTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private User $admin;

    private User $sales;

    private User $adminGudang;

    private StockLocation $external;

    private string $adminToken;

    private string $salesToken;

    private string $adminGudangToken;

    private int $keySeq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = Store::query()->orderBy('id')->firstOrFail();
        $this->admin = User::factory()->administrator()->inStore($this->store)->create();
        $this->sales = User::factory()->sales()->inStore($this->store)->create();
        $this->external = StockLocation::withoutGlobalScopes()->create([
            'store_id' => $this->store->id,
            'type' => StockLocation::TYPE_EXTERNAL,
            'name' => 'Gudang Luar Utama',
            'is_active' => true,
        ]);
        $this->adminGudang = User::factory()->adminGudang($this->external->id)->inStore($this->store)->create();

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

    public function test_sales_employee_with_prices_and_warehouse_access_rejected(): void
    {
        $external = $this->makeExternal('Gudang Belakang');
        $product = $this->makeProduct('MA-001', 10);

        // Akses warehouse lama ditolak validasi.
        $this->as($this->adminToken)->postJson('/api/v1/admin/employees', [
            'name' => 'Sari Serbabisa',
            'username' => 'sari_serba',
            'password' => 'InitialPass123!',
            'accesses' => ['warehouse', 'sales'],
        ])->assertStatus(422);

        $created = $this->as($this->adminToken)
            ->postJson('/api/v1/admin/employees', [
                'name' => 'Sari Serbabisa',
                'username' => 'sari_serba',
                'password' => 'InitialPass123!',
                'accesses' => ['sales'],
                'stock_location_id' => $external->id,
            ])
            ->assertCreated()
            ->assertJsonPath('data.user.role', 'sales')
            ->assertJsonPath('data.user.accesses', ['sales'])
            ->assertJsonPath('data.user.stock_location_id', null);
        $employeeId = (int) $created->json('data.user.id');
        $this->assertSame(
            ['sales'],
            UserAccess::query()->where('user_id', $employeeId)->orderBy('access')->pluck('access')->all(),
        );

        $this->as($this->adminToken)
            ->getJson('/api/v1/admin/employees?search=sari_serba')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.accesses', ['sales']);

        $this->app['auth']->forgetGuards();
        $login = $this->postJson('/api/v1/auth/mobile/login', [
            'username' => 'sari_serba',
            'password' => 'InitialPass123!',
        ])->assertOk()
            ->assertJsonPath('data.user.role', 'sales')
            ->assertJsonPath('data.user.accesses', ['sales']);
        $token = (string) $login->json('data.token');

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/mobile/login', [
            'username' => 'sari_serba',
            'password' => 'InitialPass123!',
        ])->assertStatus(409);

        $this->as($token)->getJson('/api/v1/products')
            ->assertOk()
            ->assertJsonPath('data.items.0.item_code', $product->item_code)
            ->assertJsonPath('data.items.0.selling_price_piece', '10000.00');
        $this->as($token)->getJson("/api/v1/inventory/products/{$product->id}")
            ->assertOk()
            ->assertJsonPath('data.product.selling_price_piece', '10000.00');

        // Endpoint gudang lama ditolak 410 untuk siapa pun.
        $this->as($token)->getJson('/api/v1/warehouse/products')
            ->assertStatus(410)->assertJsonPath('error.code', 'ROLE_WAREHOUSE_REMOVED');
        $this->as($token)->getJson('/api/v1/admin/employees')->assertForbidden();
        $this->as($token)->getJson('/api/v1/admin/reports/summary')->assertForbidden();
        $this->as($token)->getJson('/api/v1/admin-gudang/products')->assertForbidden();
        $this->as($token)->getJson('/api/v1/checklists')->assertForbidden();

        $salesList = $this->as($this->adminToken)->getJson('/api/v1/admin/sales?search=sari_serba')
            ->assertOk()->assertJsonPath('data.pagination.total', 1);
        $this->assertSame(['sales'], $salesList->json('data.items.0.accesses'));
        $this->as($this->adminToken)->getJson('/api/v1/admin/warehouse-users?search=sari_serba')
            ->assertStatus(410);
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

        $pending = $this->as($token)
            ->patchJson("/api/v1/admin-gudang/products/{$product->id}", [
                'quantity_pieces' => 8, 'reason' => 'Opname multi-akses',
            ])
            ->assertStatus(202)
            ->assertJsonPath('data.approval_required', true)
            ->assertJsonPath('data.product.quantity_pieces', 7)
            ->assertJsonPath('data.quantity_requested', 8)
            ->assertJsonMissingPath('data.product.selling_price_piece');
        $this->as($this->adminToken)
            ->postJson('/api/v1/admin/qty-approvals/'.$pending->json('data.qty_approval.id').'/approve')
            ->assertOk()
            ->assertJsonPath('data.qty_approval.status', 'approved');

        // Endpoint gudang lama ditolak 410.
        $this->as($token)->getJson('/api/v1/warehouse/products')->assertStatus(410);
        $this->as($token)->getJson('/api/v1/admin/employees')->assertForbidden();
    }

    public function test_revoking_access_applies_next_request_keeping_other_access_and_session(): void
    {
        $this->makeProduct('MA-003', 10);
        [$employee, $token] = $this->createEmployee('citra_serba', ['sales', 'admin_gudang'], $this->external->id);

        $this->as($token)->getJson('/api/v1/products')->assertOk();
        $this->as($token)->getJson('/api/v1/admin-gudang/products')->assertOk();

        // Cabut sales: request berikutnya ke endpoint sales 403,
        // admin_gudang dan sesi yang sama tetap jalan.
        $this->as($this->adminToken)
            ->patchJson("/api/v1/admin/employees/{$employee->id}", ['accesses' => ['admin_gudang']])
            ->assertOk()
            ->assertJsonPath('data.user.role', 'admin_gudang')
            ->assertJsonPath('data.user.accesses', ['admin_gudang'])
            ->assertJsonPath('data.user.stock_location_id', $this->external->id);

        $this->as($token)->getJson('/api/v1/products')->assertForbidden();
        $this->as($token)->getJson('/api/v1/orders')->assertForbidden();
        $this->as($token)->getJson('/api/v1/admin-gudang/products')->assertOk();
        $this->as($token)->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.role', 'admin_gudang')
            ->assertJsonPath('data.user.accesses', ['admin_gudang']);

        // Akses kosong / administrator / warehouse ditolak; duplikat didedupe.
        $this->as($this->adminToken)
            ->patchJson("/api/v1/admin/employees/{$employee->id}", ['accesses' => []])
            ->assertStatus(422);
        $this->as($this->adminToken)
            ->patchJson("/api/v1/admin/employees/{$employee->id}", ['accesses' => ['administrator']])
            ->assertStatus(422);
        $this->as($this->adminToken)
            ->patchJson("/api/v1/admin/employees/{$employee->id}", ['accesses' => ['warehouse']])
            ->assertStatus(422);
        $this->as($this->adminToken)
            ->patchJson("/api/v1/admin/employees/{$employee->id}", ['accesses' => ['sales', 'sales', 'admin_gudang']])
            ->assertOk()
            ->assertJsonPath('data.user.accesses', ['sales', 'admin_gudang']);
        $this->as($token)->getJson('/api/v1/products')->assertOk();

        $this->as($this->adminToken)
            ->patchJson("/api/v1/admin/employees/{$employee->id}", ['is_active' => false])
            ->assertOk()->assertJsonPath('data.user.is_active', false);
        $this->as($token)->getJson('/api/v1/auth/me')->assertStatus(401);
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/mobile/login', [
            'username' => 'citra_serba', 'password' => 'InitialPass123!',
        ])->assertStatus(401);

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
        ])->assertOk()->assertJsonPath('data.user.accesses', ['sales', 'admin_gudang']);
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
        $this->createEmployee('sales_pembanding', ['sales']);
        $this->as($this->adminToken)
            ->patchJson("/api/v1/admin/employees/{$employee->id}", ['username' => 'sales_pembanding'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'USERNAME_TAKEN')
            ->assertJsonPath('error.message', 'Username sudah terpakai.')
            ->assertJsonPath('error.details.username.0', 'Username sudah terpakai.');
        $this->as($this->adminToken)
            ->patchJson("/api/v1/admin/employees/{$employee->id}", [
                'name' => 'Dodi Baru', 'username' => 'dodi_baru',
            ])->assertOk()
            ->assertJsonPath('data.user.name', 'Dodi Baru')
            ->assertJsonPath('data.user.username', 'dodi_baru')
            ->assertJsonPath('data.user.accesses', ['sales']);
    }

    public function test_duplicate_username_on_create_and_update_returns_username_taken(): void
    {
        [$employee] = $this->createEmployee('karyawan_satu', ['sales']);

        // Buat karyawan dengan username yang sama: kode spesifik,
        // pesan jelas, tanpa error database mentah, akun tidak dobel.
        $duplicate = $this->as($this->adminToken)->postJson('/api/v1/admin/employees', [
            'name' => 'Karyawan Duplikat',
            'username' => 'karyawan_satu',
            'password' => 'InitialPass123!',
            'accesses' => ['sales'],
        ]);
        $duplicate->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'USERNAME_TAKEN')
            ->assertJsonPath('error.message', 'Username sudah terpakai.')
            ->assertJsonPath('error.details.username.0', 'Username sudah terpakai.');
        $this->assertStringNotContainsString('SQLSTATE', $duplicate->getContent());
        $this->assertStringNotContainsString('UNIQUE constraint', $duplicate->getContent());
        $this->assertStringNotContainsString('Duplicate entry', $duplicate->getContent());
        $this->assertSame(1, User::query()->where('username', 'karyawan_satu')->count());

        // Username unik global: milik administrator pun ditolak
        // dengan respons yang sama.
        User::factory()->administrator()->inStore($this->store)->create(['username' => 'admin_pemilik']);
        $this->as($this->adminToken)->postJson('/api/v1/admin/employees', [
            'name' => 'Peniru Admin',
            'username' => 'admin_pemilik',
            'password' => 'InitialPass123!',
            'accesses' => ['sales'],
        ])->assertStatus(422)
            ->assertJsonPath('error.code', 'USERNAME_TAKEN')
            ->assertJsonPath('error.message', 'Username sudah terpakai.');

        // Username unik global lintas toko: milik karyawan toko
        // lain juga ditolak, bukan hanya username di toko sendiri.
        $storeB = Store::query()->create(['name' => 'Toko B Username', 'is_active' => true]);
        User::factory()->sales()->inStore($storeB)->create(['username' => 'karyawan_toko_lain']);
        $this->as($this->adminToken)->postJson('/api/v1/admin/employees', [
            'name' => 'Peniru Toko Lain',
            'username' => 'karyawan_toko_lain',
            'password' => 'InitialPass123!',
            'accesses' => ['sales'],
        ])->assertStatus(422)
            ->assertJsonPath('error.code', 'USERNAME_TAKEN')
            ->assertJsonPath('error.message', 'Username sudah terpakai.');

        // Edit tanpa ganti username (username sama persis) tetap lolos.
        $this->as($this->adminToken)
            ->patchJson("/api/v1/admin/employees/{$employee->id}", [
                'name' => 'Karyawan Satu Baru',
                'username' => 'karyawan_satu',
            ])->assertOk()
            ->assertJsonPath('data.user.name', 'Karyawan Satu Baru')
            ->assertJsonPath('data.user.username', 'karyawan_satu');

        // Edit ganti ke username milik user lain ditolak pesan sama
        // dan username di database tidak berubah.
        User::factory()->sales()->inStore($this->store)->create(['username' => 'sales_lain']);
        $this->as($this->adminToken)
            ->patchJson("/api/v1/admin/employees/{$employee->id}", ['username' => 'sales_lain'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'USERNAME_TAKEN')
            ->assertJsonPath('error.message', 'Username sudah terpakai.')
            ->assertJsonPath('error.details.username.0', 'Username sudah terpakai.');
        $this->as($this->adminToken)
            ->patchJson("/api/v1/admin/employees/{$employee->id}", ['username' => 'karyawan_toko_lain'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'USERNAME_TAKEN')
            ->assertJsonPath('error.message', 'Username sudah terpakai.');
        $this->assertSame('karyawan_satu', $employee->refresh()->username);

        // Validasi lain yang bukan username duplikat tetap generik.
        $this->as($this->adminToken)->postJson('/api/v1/admin/employees', [
            'name' => 'Akses Salah',
            'username' => 'akses_salah',
            'password' => 'InitialPass123!',
            'accesses' => ['warehouse'],
        ])->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');
    }

    public function test_employee_store_isolation_and_administrator_not_manageable(): void
    {
        [$employeeA, $tokenA] = $this->createEmployee('eka_serba', ['sales', 'admin_gudang'], $this->external->id);
        $this->makeProduct('MA-004', 10);
        $storeB = Store::query()->create(['name' => 'Toko B', 'is_active' => true]);
        $adminB = User::factory()->administrator()->inStore($storeB)->create();
        $employeeB = User::factory()->accesses(['sales'])->inStore($storeB)->create();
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
        $this->as($tokenA)->getJson('/api/v1/admin-gudang/products?search='.$productB->item_code)
            ->assertOk()->assertJsonPath('data.pagination.total', 0);
    }

    public function test_admin_and_admin_gudang_checklist_split_locations(): void
    {
        $storeLocation = $this->storeLocation();
        $external = $this->makeExternal('Gudang Belakang');

        $product = $this->makeProduct('MA-005', 10);
        $this->setLocationStock($product, [$storeLocation->id => 5, $external->id => 5]);

        [, $token] = $this->createEmployee('fajar_gudang', ['admin_gudang'], $external->id);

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

        // Admin utama melihat kedua kelompok dan boleh memutasi keduanya.
        $detail = $this->as($this->adminToken)->getJson("/api/v1/checklists/{$orderId}")
            ->assertOk()
            ->assertJsonCount(2, 'data.checklist_detail.groups')
            ->assertJsonPath('data.checklist_detail.groups.0.location.type', 'store')
            ->assertJsonPath('data.checklist_detail.groups.0.checklist.can_mutate', true)
            ->assertJsonPath('data.checklist_detail.groups.1.location.name', 'Gudang Belakang')
            ->assertJsonPath('data.checklist_detail.groups.1.checklist.can_mutate', true);
        $storeItemId = (int) $detail->json('data.checklist_detail.groups.0.items.0.id');
        $externalItemId = (int) $detail->json('data.checklist_detail.groups.1.items.0.id');

        // Admin_gudang hanya melihat/mencentang gudang luarnya.
        $this->as($token)->getJson("/api/v1/checklists/{$orderId}")
            ->assertOk()
            ->assertJsonCount(1, 'data.checklist_detail.groups')
            ->assertJsonPath('data.checklist_detail.groups.0.location.name', 'Gudang Belakang')
            ->assertJsonPath('data.checklist_detail.groups.0.checklist.can_mutate', true);
        $this->as($token)->patchJson("/api/v1/checklists/{$orderId}/items/{$storeItemId}", ['is_checked' => true])
            ->assertNotFound();
        $this->as($token)->patchJson("/api/v1/checklists/{$orderId}/items/{$externalItemId}", ['is_checked' => true])
            ->assertOk();
        $this->as($this->adminToken)->patchJson("/api/v1/checklists/{$orderId}/items/{$storeItemId}", ['is_checked' => true])
            ->assertOk();

        // Hasil centang admin_gudang tersinkron di payload admin utama.
        $this->as($this->adminToken)->getJson("/api/v1/checklists/{$orderId}")
            ->assertOk()
            ->assertJsonPath('data.checklist_detail.groups.1.items.0.is_checked', true)
            ->assertJsonPath('data.checklist_detail.checklist.checked_items', 2);

        // Complete admin tanpa lokasi ambigu (422); per lokasi ok.
        $this->as($this->adminToken)->postJson("/api/v1/checklists/{$orderId}/complete")
            ->assertStatus(422)->assertJsonPath('error.code', 'CHECKLIST_LOCATION_REQUIRED');
        $this->as($this->adminToken)->postJson("/api/v1/checklists/{$orderId}/complete", [
            'stock_location_id' => $storeLocation->id,
        ])->assertOk()
            ->assertJsonPath('data.checklist_detail.groups.0.checklist.status', 'completed')
            ->assertJsonPath('data.checklist_detail.groups.1.checklist.status', 'in_progress');
        $this->as($token)->postJson("/api/v1/checklists/{$orderId}/complete")
            ->assertOk()
            ->assertJsonPath('data.checklist_detail.groups.0.checklist.status', 'completed');

        $this->as($token)->getJson('/api/v1/products')->assertForbidden();
        $this->as($token)->getJson('/api/v1/orders')->assertForbidden();
    }

    public function test_delete_employee_without_history_deletes_with_history_deactivates(): void
    {
        $product = $this->makeProduct('MA-006', 10);

        // Tanpa riwayat: hapus permanen beserta pivot-nya.
        [$fresh] = $this->createEmployee('gita_baru', ['sales', 'admin_gudang'], $this->external->id);
        $this->as($this->adminToken)->deleteJson("/api/v1/admin/employees/{$fresh->id}")
            ->assertOk()
            ->assertJsonPath('data.result', 'deleted')
            ->assertJsonPath('data.deleted', true)
            ->assertJsonPath('data.user.accesses', ['sales', 'admin_gudang']);
        $this->assertNull(User::query()->find($fresh->id));
        $this->assertSame(0, UserAccess::query()->where('user_id', $fresh->id)->count());

        // Berriwayat pesanan sales: hanya dinonaktifkan + sesi dicabut.
        [$busy, $busyToken] = $this->createEmployee('hadi_sibuk', ['sales', 'admin_gudang'], $this->external->id);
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
            ->assertJsonPath('data.user.accesses', ['sales', 'admin_gudang']);
        $this->assertNotNull(User::query()->find($busy->id));
        $this->as($busyToken)->getJson('/api/v1/auth/me')->assertStatus(401);

        // Jalur hapus gudang lama ditolak 410; akun tetap utuh.
        [$busy2, $busy2Token] = $this->createEmployee('ira_sibuk', ['sales', 'admin_gudang'], $this->external->id);
        $this->as($busy2Token)->postJson('/api/v1/orders', [
            'idempotency_key' => $this->key('draft-busy2'),
            'customer_name' => 'Pelanggan Uji',
            'items' => [['product_id' => $product->id, 'input_quantity' => 1, 'input_unit' => 'pcs']],
        ])->assertCreated();
        $this->as($this->adminToken)->deleteJson("/api/v1/admin/warehouse-users/{$busy2->id}")
            ->assertStatus(410);
        $this->assertNotNull(User::query()->find($busy2->id));
    }

    public function test_legacy_single_role_endpoints_and_migration_backfill(): void
    {
        $external = $this->makeExternal('Gudang Belakang');
        $this->makeProduct('MA-007', 10);

        $salesCreated = $this->as($this->adminToken)->postJson('/api/v1/admin/sales', [
            'name' => 'Sales Lama', 'username' => 'sales_lama', 'password' => 'InitialPass123!',
        ])->assertCreated()
            ->assertJsonPath('data.user.role', 'sales')
            ->assertJsonPath('data.user.accesses', ['sales']);
        $legacySales = User::query()->findOrFail($salesCreated->json('data.user.id'));
        $this->as($legacySales->createToken('s')->plainTextToken)
            ->getJson('/api/v1/products')->assertOk();
        $this->as($legacySales->createToken('s2')->plainTextToken)
            ->getJson('/api/v1/warehouse/products')->assertStatus(410);

        // Jalur gudang lama ditolak; admin_gudang dibuat lewat karyawan.
        $this->as($this->adminToken)->postJson('/api/v1/admin/warehouse-users', [
            'name' => 'Gudang Lama', 'username' => 'gudang_lama', 'password' => 'InitialPass123!',
        ])->assertStatus(410)->assertJsonPath('error.code', 'ROLE_WAREHOUSE_REMOVED');

        [$legacyAg, $agToken] = $this->createEmployee('ag_lama', ['admin_gudang'], $external->id);
        $this->as($agToken)->getJson('/api/v1/admin-gudang/products')->assertOk();
        $this->as($agToken)->getJson('/api/v1/products')->assertForbidden();
        $this->as($agToken)->getJson('/api/v1/warehouse/products')->assertStatus(410);

        // Akun role warehouse manual tanpa pivot tidak punya akses.
        $legacyWarehouse = User::factory()->inStore($this->store)->create([
            'username' => 'warehouse_manual', 'role' => 'warehouse',
        ]);
        $this->assertSame([], $legacyWarehouse->fresh()->accessList());
        $this->as($legacyWarehouse->createToken('w')->plainTextToken)
            ->getJson('/api/v1/checklists')->assertForbidden();

        // Migrasi pivot lama tetap mem-backfill sales/admin_gudang;
        // administrator tidak masuk pivot.
        Schema::drop('user_accesses');
        $migration = require database_path('migrations/2026_12_28_210000_create_user_accesses_table.php');
        $migration->up();

        $this->assertTrue(Schema::hasTable('user_accesses'));
        $this->assertDatabaseHas('user_accesses', ['user_id' => $legacySales->id, 'access' => 'sales']);
        $this->assertDatabaseHas('user_accesses', ['user_id' => $legacyAg->id, 'access' => 'admin_gudang']);
        $this->assertDatabaseMissing('user_accesses', ['user_id' => $this->admin->id]);

        $migration->down();
        $this->assertFalse(Schema::hasTable('user_accesses'));
        $migration->up();
        $this->assertTrue(Schema::hasTable('user_accesses'));
    }
}
