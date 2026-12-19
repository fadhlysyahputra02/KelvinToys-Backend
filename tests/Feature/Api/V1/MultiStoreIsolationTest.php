<?php

namespace Tests\Feature\Api\V1;

use App\Models\AuditLog;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Illuminate\Contracts\Broadcasting\Factory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MultiStoreIsolationTest extends TestCase
{
    use RefreshDatabase;

    private Store $storeA;

    private Store $storeB;

    private User $adminA;

    private User $adminB;

    private string $tokenA;

    private string $tokenB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->storeA = Store::query()->orderBy('id')->firstOrFail();
        $this->storeA->update(['name' => 'Toko A']);
        $this->storeB = Store::query()->create(['name' => 'Toko B', 'is_active' => true]);

        $this->adminA = User::factory()->administrator()->inStore($this->storeA)->create();
        $this->adminB = User::factory()->administrator()->inStore($this->storeB)->create();
        $this->tokenA = $this->adminA->createToken('a')->plainTextToken;
        $this->tokenB = $this->adminB->createToken('b')->plainTextToken;
    }

    private function as(string $token): static
    {
        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $this->defaultCookies = [];
        $this->flushSession();

        return $this->withToken($token);
    }

    private function createProductViaApi(string $token, string $code, string $name): int
    {
        $response = $this->as($token)->postJson('/api/v1/admin/products', [
            'item_code' => $code,
            'name' => $name,
            'pieces_per_box' => 12,
            'selling_price_piece' => '10000',
            'selling_price_box' => '110000',
            'acknowledge_similar_name' => true,
        ])->assertCreated();

        return (int) $response->json('data.product.id');
    }

    public function test_same_item_code_allowed_in_different_stores_but_not_within_store(): void
    {
        $productA = $this->createProductViaApi($this->tokenA, 'BNK-001', 'Boneka A');
        $productB = $this->createProductViaApi($this->tokenB, 'BNK-001', 'Boneka B');

        $this->assertNotSame($productA, $productB);
        $this->assertSame($this->storeA->id, Product::withoutGlobalScopes()->findOrFail($productA)->store_id);
        $this->assertSame($this->storeB->id, Product::withoutGlobalScopes()->findOrFail($productB)->store_id);

        // Duplikat di toko yang sama tetap ditolak.
        $this->as($this->tokenA)->postJson('/api/v1/admin/products', [
            'item_code' => 'BNK-001',
            'name' => 'Boneka Duplikat',
            'pieces_per_box' => 12,
            'selling_price_piece' => '10000',
            'selling_price_box' => '110000',
            'acknowledge_similar_name' => true,
        ])->assertStatus(422);
    }

    public function test_product_list_search_and_direct_access_do_not_cross_stores(): void
    {
        $productA = $this->createProductViaApi($this->tokenA, 'BNK-001', 'Boneka Rahasia A');
        $this->createProductViaApi($this->tokenB, 'BNK-002', 'Boneka B');

        $listB = $this->as($this->tokenB)->getJson('/api/v1/products?search=BNK')->assertOk();
        $codes = collect($listB->json('data.items'))->pluck('item_code')->all();
        $this->assertSame(['BNK-002'], $codes);

        $searchB = $this->as($this->tokenB)->getJson('/api/v1/inventory/products?search=Rahasia')->assertOk();
        $this->assertSame([], $searchB->json('data.items'));

        // Menebak ID produk toko lain = tidak ditemukan.
        $this->as($this->tokenB)->getJson("/api/v1/products/{$productA}")->assertNotFound();
        $this->as($this->tokenB)->getJson("/api/v1/inventory/products/{$productA}")->assertNotFound();
        $this->as($this->tokenB)->patchJson("/api/v1/admin/products/{$productA}", [
            'version' => 1,
            'name' => 'Diubah Toko B',
            'acknowledge_similar_name' => true,
        ])->assertNotFound();
        $this->as($this->tokenB)->deleteJson("/api/v1/admin/products/{$productA}", [
            'version' => 1,
        ])->assertNotFound();

        $this->assertSame('Boneka Rahasia A', Product::withoutGlobalScopes()->findOrFail($productA)->name);
    }

    public function test_customers_do_not_cross_stores(): void
    {
        $created = $this->as($this->tokenA)->postJson('/api/v1/admin/customers', [
            'name' => 'Pelanggan Rahasia A',
        ])->assertCreated();
        $customerA = (int) $created->json('data.customer.id');

        $listB = $this->as($this->tokenB)->getJson('/api/v1/customers?search=Rahasia')->assertOk();
        $this->assertSame([], $listB->json('data.items'));

        $this->as($this->tokenB)->getJson("/api/v1/customers/{$customerA}")->assertNotFound();
        $this->as($this->tokenB)->patchJson("/api/v1/admin/customers/{$customerA}", [
            'version' => 1,
            'name' => 'Diubah B',
            'acknowledge_similar_name' => true,
        ])->assertNotFound();
    }

    public function test_sales_accounts_are_bound_to_admin_store(): void
    {
        $created = $this->as($this->tokenA)->postJson('/api/v1/admin/sales', [
            'name' => 'Sales A',
            'username' => 'sales_toko_a',
            'password' => 'SalesStrongPass123!',
        ])->assertCreated();
        $salesA = (int) $created->json('data.user.id');
        $this->assertSame($this->storeA->id, User::query()->findOrFail($salesA)->store_id);

        $listB = $this->as($this->tokenB)->getJson('/api/v1/admin/sales?search=sales_toko_a')->assertOk();
        $this->assertSame([], $listB->json('data.items'));

        $this->as($this->tokenB)->patchJson("/api/v1/admin/sales/{$salesA}", [
            'name' => 'Diambil B',
        ])->assertNotFound();
        $this->as($this->tokenB)->patchJson("/api/v1/admin/sales/{$salesA}/status", [
            'is_active' => false,
        ])->assertNotFound();
        $this->as($this->tokenB)->postJson("/api/v1/admin/sales/{$salesA}/reset-password", [
            'password' => 'PasswordBaru123!',
        ])->assertNotFound();

        $this->assertTrue((bool) User::query()->findOrFail($salesA)->is_active);
    }

    public function test_orders_idempotency_and_reports_do_not_cross_stores(): void
    {
        $salesA = User::factory()->sales()->inStore($this->storeA)->create();
        $salesB = User::factory()->sales()->inStore($this->storeB)->create();
        $salesTokenA = $salesA->createToken('sa')->plainTextToken;
        $salesTokenB = $salesB->createToken('sb')->plainTextToken;

        $productA = Product::withoutGlobalScopes()->create([
            'store_id' => $this->storeA->id,
            'item_code' => 'BNK-001',
            'name' => 'Boneka A',
            'normalized_name' => 'boneka a',
            'pieces_per_box' => 10,
            'selling_price_piece' => '10000.00',
            'selling_price_box' => '95000.00',
            'is_active' => true,
            'version' => 1,
        ]);
        Product::withoutGlobalScopes()->whereKey($productA->id)->update([
            'sellable_stock' => 50,
            'has_stock_history' => true,
            'latest_cost_piece' => '7000.00',
        ]);

        // Idempotency key yang sama boleh dipakai toko lain.
        $orderA = $this->as($salesTokenA)->postJson('/api/v1/orders', [
            'idempotency_key' => 'kunci-sama',
            'customer_name' => 'Pelanggan A',
            'items' => [[
                'product_id' => $productA->id,
                'input_quantity' => 2,
                'input_unit' => 'pcs',
            ]],
        ])->assertCreated();
        $orderAId = (int) $orderA->json('data.order.id');

        $orderB = $this->as($salesTokenB)->postJson('/api/v1/orders', [
            'idempotency_key' => 'kunci-sama',
        ])->assertCreated();
        $this->assertNotSame($orderAId, (int) $orderB->json('data.order.id'));

        // Pesanan toko A tidak terlihat/diakses dari toko B.
        $this->as($salesTokenB)->getJson("/api/v1/orders/{$orderAId}")->assertNotFound();
        $listB = $this->as($salesTokenB)->getJson('/api/v1/orders?search=Pelanggan')->assertOk();
        $this->assertSame([], $listB->json('data.items'));
        $this->as($this->tokenB)->postJson("/api/v1/admin/orders/{$orderAId}/finalize-preview", [
            'discounts' => [],
        ])->assertNotFound();

        // Finalisasi di toko A, lalu laporan & invoice tidak menyeberang.
        $confirm = $this->as($salesTokenA)->postJson("/api/v1/orders/{$orderAId}/confirm", [
            'idempotency_key' => 'konfirmasi-a-123',
            'version' => (int) $orderA->json('data.order.version'),
        ])->assertOk();

        $discounts = collect($orderA->json('data.order.items'))->map(fn ($item): array => [
            'order_item_id' => $item['id'],
            'discount_amount' => '0.00',
        ])->all();

        $preview = $this->as($this->tokenA)->postJson("/api/v1/admin/orders/{$orderAId}/finalize-preview", [
            'discounts' => $discounts,
        ])->assertOk();

        $finalized = $this->as($this->tokenA)->postJson("/api/v1/admin/orders/{$orderAId}/finalize", [
            'idempotency_key' => 'final-a-123456',
            'expected_version' => (int) $confirm->json('data.order.version'),
            'preview_fingerprint' => (string) $preview->json('data.preview.preview_fingerprint'),
            'acknowledge_below_cost' => true,
            'discounts' => $discounts,
            'payment' => [
                'transfer_amount' => '0.00',
                'cash_tendered' => (string) $preview->json('data.preview.totals.net_total'),
            ],
        ]);
        $finalized->assertCreated();
        $saleAId = (int) $finalized->json('data.sale.id');

        $today = now('Asia/Jakarta')->format('Y-m-d');
        $summaryA = $this->as($this->tokenA)
            ->getJson("/api/v1/admin/reports/summary?date_from={$today}&date_to={$today}")
            ->assertOk();
        $this->assertSame('20000.00', $summaryA->json('data.profit_summary.net_sales'));

        $summaryB = $this->as($this->tokenB)
            ->getJson("/api/v1/admin/reports/summary?date_from={$today}&date_to={$today}")
            ->assertOk();
        $this->assertSame('0.00', $summaryB->json('data.profit_summary.net_sales'));

        $byProductB = $this->as($this->tokenB)
            ->getJson("/api/v1/admin/reports/by-product?date_from={$today}&date_to={$today}")
            ->assertOk();
        $this->assertSame([], $byProductB->json('data.items'));

        // Invoice memakai nama toko pemilik penjualan dan tidak bisa dibuka toko lain.
        $this->as($this->tokenA)->getJson("/api/v1/admin/sales/{$saleAId}/invoice")
            ->assertOk()
            ->assertJsonPath('data.store.name', 'Toko A');
        $this->as($this->tokenB)->getJson("/api/v1/admin/sales/{$saleAId}/invoice")->assertNotFound();
        $this->as($salesTokenB)->getJson("/api/v1/sales/{$saleAId}")->assertNotFound();

        // Audit log tercatat per toko.
        $this->assertTrue(AuditLog::withoutGlobalScopes()
            ->where('store_id', $this->storeA->id)
            ->exists());
        $this->assertFalse(AuditLog::withoutGlobalScopes()
            ->where('store_id', $this->storeB->id)
            ->where('entity_id', $saleAId)
            ->exists());
    }

    public function test_broadcast_channel_authorization_is_per_store(): void
    {
        // Driver null membuat /broadcasting/auth selalu 200 tanpa memeriksa
        // callback channel; ganti ke reverb dummy dan daftarkan ulang channel.
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => 'test-app',
            'broadcasting.connections.reverb.options.host' => '127.0.0.1',
            'broadcasting.connections.reverb.options.port' => 9,
            'broadcasting.connections.reverb.options.scheme' => 'http',
            'broadcasting.connections.reverb.options.useTLS' => false,
        ]);
        $this->app->make(Factory::class)->purge();
        require base_path('routes/channels.php');

        $productA = $this->createProductViaApi($this->tokenA, 'BNK-001', 'Boneka A');

        $this->as($this->tokenA)->postJson('/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => "private-store.{$this->storeA->id}.inventory.updates",
        ])->assertOk();

        $channelRes = $this->as($this->tokenB)->postJson('/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => "private-store.{$this->storeA->id}.inventory.updates",
        ]);
        $channelRes->assertForbidden();

        $this->as($this->tokenB)->postJson('/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => "private-store.{$this->storeB->id}.inventory.product.{$productA}",
        ])->assertForbidden();

        // Channel lama yang global tidak lagi diizinkan.
        $this->as($this->tokenA)->postJson('/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => 'private-inventory.updates',
        ])->assertForbidden();
    }

    public function test_create_store_cli_creates_store_with_first_admin(): void
    {
        $this->artisan('app:create-store')
            ->expectsQuestion('Nama toko', 'Toko Cabang Baru')
            ->expectsQuestion('Nama tampilan administrator', 'Admin Cabang')
            ->expectsQuestion('Username login administrator', 'admin_cabang')
            ->expectsQuestion('Password administrator (minimal 8 karakter)', 'CabangStrongPass123!')
            ->expectsQuestion('Konfirmasi password administrator', 'CabangStrongPass123!')
            ->assertSuccessful();

        $admin = User::query()->where('username', 'admin_cabang')->firstOrFail();
        $this->assertSame(User::ROLE_ADMINISTRATOR, $admin->role);
        $this->assertSame('Toko Cabang Baru', $admin->store->name);
        $this->assertNotSame($this->storeA->id, $admin->store_id);

        $token = $admin->createToken('cabang')->plainTextToken;
        $this->as($token)->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.store.name', 'Toko Cabang Baru')
            ->assertJsonPath('data.user.store_id', $admin->store_id);

        // Toko baru mulai kosong.
        $list = $this->as($token)->getJson('/api/v1/products')->assertOk();
        $this->assertSame([], $list->json('data.items'));
    }

    public function test_create_admin_cli_attaches_to_first_store(): void
    {
        $this->artisan('app:create-admin')
            ->expectsQuestion('Nama tampilan administrator', 'Owner Kedua')
            ->expectsQuestion('Username login administrator', 'owner_kedua')
            ->expectsQuestion('Password administrator (minimal 8 karakter)', 'OwnerStrongPass123!')
            ->expectsQuestion('Konfirmasi password administrator', 'OwnerStrongPass123!')
            ->assertSuccessful();

        $admin = User::query()->where('username', 'owner_kedua')->firstOrFail();
        $this->assertSame($this->storeA->id, $admin->store_id);
    }

    public function test_first_store_exists_from_migration_for_legacy_data(): void
    {
        $first = Store::query()->orderBy('id')->firstOrFail();
        $this->assertTrue((bool) $first->is_active);
        $this->assertNotSame('', trim($first->name));
    }
}
