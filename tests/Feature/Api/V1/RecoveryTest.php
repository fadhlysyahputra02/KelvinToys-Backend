<?php

namespace Tests\Feature\Api\V1;

use App\Models\IdempotencyKey;
use App\Models\Product;
use App\Models\StockReceipt;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RecoveryTest extends TestCase
{
    use RefreshDatabase;

    private function createProduct(array $overrides = []): Product
    {
        $product = new Product();
        $product->forceFill(array_merge([
            'item_code' => 'KT-REC-'.strtoupper(substr(uniqid(), -6)),
            'name' => 'Mainan Recovery',
            'normalized_name' => 'mainan recovery',
            'pieces_per_box' => 10,
            'selling_price_piece' => '10000.00',
            'selling_price_box' => '95000.00',
            'sellable_stock' => 20,
            'reserved_stock' => 0,
            'unsellable_stock' => 0,
            'return_pending_inspection_stock' => 0,
            'latest_cost_piece' => '6000.00',
            'has_stock_history' => true,
            'is_active' => true,
            'version' => 1,
            'inventory_revision' => 1,
        ], $overrides));
        $product->save();

        return $product->refresh();
    }

    public function test_commit_succeeds_lost_response_recovered_and_retry_has_no_double_effect(): void
    {
        $admin = User::factory()->administrator()->create();
        $product = $this->createProduct(['sellable_stock' => 10]);

        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $adminToken = $admin->createToken('adm-rec')->plainTextToken;

        $restockPayload = [
            'idempotency_key' => 'rec-restock-001',
            'notes' => 'Network drop test',
            'items' => [[
                'product_id' => $product->id,
                'input_quantity' => 5,
                'input_unit' => 'pcs',
                'unit_cost_piece' => '6000.00',
                'set_as_latest_cost' => false,
            ]],
        ];

        // Server commits restock
        $created = $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/restock', $restockPayload)
            ->assertCreated();
        $receiptId = (int) $created->json('data.receipt.id');

        // Client thinks response was lost -> calls recovery lookup
        $this->withToken($adminToken)
            ->getJson('/api/v1/recovery/operations?operation=inventory.restock&idempotency_key=rec-restock-001')
            ->assertOk()
            ->assertJsonPath('data.recovery_status', 'succeeded')
            ->assertJsonPath('data.found', true)
            ->assertJsonPath('data.safe_to_retry_same_key', true)
            ->assertJsonPath('data.resource_type', 'stock_receipt')
            ->assertJsonPath('data.resource_id', $receiptId);

        // Client retries exact same key + payload -> replay without doubling stock
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/restock', $restockPayload)
            ->assertOk()
            ->assertJsonPath('data.idempotent_replay', true)
            ->assertJsonPath('data.receipt.id', $receiptId);

        $this->assertSame(15, $product->fresh()->sellable_stock);
        $this->assertSame(1, StockReceipt::query()->count());
    }

    public function test_lookup_is_actor_and_role_scoped_and_unknown_is_not_assumed_unprocessed(): void
    {
        $admin1 = User::factory()->administrator()->create();
        $admin2 = User::factory()->administrator()->create();
        $sales1 = User::factory()->sales()->create();
        $sales2 = User::factory()->sales()->create();
        $product = $this->createProduct(['sellable_stock' => 20]);

        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $s1Token = $sales1->createToken('s1')->plainTextToken;

        $draft = $this->withToken($s1Token)
            ->postJson('/api/v1/orders', [
                'idempotency_key' => 'rec-s1-draft-001',
                'customer_name' => 'Toko A',
                'items' => [['product_id' => $product->id, 'input_quantity' => 2, 'input_unit' => 'pcs']],
            ])
            ->assertCreated();

        // Sales 1 recovers own order WITHOUT cost fields
        $s1Lookup = $this->withToken($s1Token)
            ->getJson('/api/v1/recovery/operations?operation=orders.create&idempotency_key=rec-s1-draft-001')
            ->assertOk()
            ->assertJsonPath('data.recovery_status', 'succeeded')
            ->assertJsonPath('data.resource_id', (int) $draft->json('data.order.id'));

        $this->assertStringNotContainsString('latest_cost_piece', (string) $s1Lookup->getContent());
        $this->assertStringNotContainsString('unit_cost_snapshot', (string) $s1Lookup->getContent());

        // Sales 2 looking up Sales 1's key gets unknown (no cross-actor leak) and safe_to_assume_not_processed = false
        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $s2Token = $sales2->createToken('s2')->plainTextToken;

        $this->withToken($s2Token)
            ->getJson('/api/v1/recovery/operations?operation=orders.create&idempotency_key=rec-s1-draft-001')
            ->assertOk()
            ->assertJsonPath('data.recovery_status', 'unknown')
            ->assertJsonPath('data.found', false)
            ->assertJsonPath('data.safe_to_assume_not_processed', false);

        // Sales 1 looking up admin-only operation is rejected 403
        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $this->withToken($s1Token)
            ->getJson('/api/v1/recovery/operations?operation=orders.finalize&idempotency_key=rec-s1-draft-001')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN');

        // Admin 1 restocks; Admin 2 cannot enumerate Admin 1's key
        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $a1Token = $admin1->createToken('a1')->plainTextToken;
        $this->withToken($a1Token)
            ->postJson('/api/v1/admin/inventory/restock', [
                'idempotency_key' => 'rec-adm1-only-01',
                'items' => [['product_id' => $product->id, 'input_quantity' => 1, 'input_unit' => 'pcs', 'unit_cost_piece' => '6000.00']],
            ])
            ->assertCreated();

        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $a2Token = $admin2->createToken('a2')->plainTextToken;
        $this->withToken($a2Token)
            ->getJson('/api/v1/recovery/operations?operation=inventory.restock&idempotency_key=rec-adm1-only-01')
            ->assertOk()
            ->assertJsonPath('data.recovery_status', 'unknown')
            ->assertJsonPath('data.found', false);
    }

    public function test_expired_deleted_session_replaced_and_stale_version_recovery(): void
    {
        $admin = User::factory()->administrator()->create();
        $sales = User::factory()->sales()->create();
        $product = $this->createProduct(['sellable_stock' => 0, 'has_stock_history' => false]);

        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $adminToken = $admin->createToken('adm-exp')->plainTextToken;

        // Unified product create -> then hard delete product -> recovery shows resource_deleted
        $unified = $this->withToken($adminToken)
            ->postJson('/api/v1/admin/products/unified', [
                'idempotency_key' => 'rec-unif-del-001',
                'item_code' => 'REC-DEL-01',
                'name' => 'Barang Hapus Recovery',
                'pieces_per_box' => 6,
                'selling_price_piece' => '10000.00',
                'selling_price_box' => '55000.00',
                'is_active' => true,
            ])
            ->assertCreated();

        $createdId = (int) $unified->json('data.product.id');
        $this->withToken($adminToken)
            ->deleteJson("/api/v1/admin/products/{$createdId}", ['version' => 1])
            ->assertOk();

        $this->withToken($adminToken)
            ->getJson('/api/v1/recovery/operations?operation=admin.products.unified_create&idempotency_key=rec-unif-del-001')
            ->assertOk()
            ->assertJsonPath('data.recovery_status', 'resource_deleted')
            ->assertJsonPath('data.safe_to_retry_same_key', false);

        // Age idempotency key past recovery_window_days -> recovery returns expired
        DB::table('idempotency_keys')
            ->where('idempotency_key', 'rec-unif-del-001')
            ->update(['created_at' => now()->subDays(45)]);

        $this->withToken($adminToken)
            ->getJson('/api/v1/recovery/operations?operation=admin.products.unified_create&idempotency_key=rec-unif-del-001')
            ->assertOk()
            ->assertJsonPath('data.recovery_status', 'expired')
            ->assertJsonPath('data.safe_to_retry_same_key', false);

        // Version conflict on non-idempotent cost update returns 409 VERSION_CONFLICT
        $this->withToken($adminToken)
            ->patchJson("/api/v1/admin/products/{$product->id}/cost", [
                'version' => 1,
                'latest_cost_piece' => '7500.00',
                'reason' => 'Update pertama',
            ])
            ->assertOk();

        $this->withToken($adminToken)
            ->patchJson("/api/v1/admin/products/{$product->id}/cost", [
                'version' => 1,
                'latest_cost_piece' => '7500.00',
                'reason' => 'Retry versi lama',
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'VERSION_CONFLICT');

        // Login sales kedua ditolak; setelah logout perangkat
        // pertama, token lama tidak bisa memanggil recovery.
        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $login1 = $this->postJson('/api/v1/auth/mobile/login', [
            'username' => $sales->username,
            'password' => 'password',
            'device_name' => 'HP1',
        ])->assertOk();
        $oldToken = (string) $login1->json('data.token');

        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $this->postJson('/api/v1/auth/mobile/login', [
            'username' => $sales->username,
            'password' => 'password',
            'device_name' => 'HP2',
        ])->assertStatus(409)
            ->assertJsonPath('error.code', 'SALES_ALREADY_LOGGED_IN');

        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $this->withToken($oldToken)->postJson('/api/v1/auth/logout')->assertOk();

        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $this->postJson('/api/v1/auth/mobile/login', [
            'username' => $sales->username,
            'password' => 'password',
            'device_name' => 'HP2',
        ])->assertOk();

        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $revoked = $this->withToken($oldToken)
            ->getJson('/api/v1/recovery/operations?operation=orders.create&idempotency_key=rec-old-sess')
            ->assertStatus(401);
        $this->assertContains($revoked->json('error.code'), ['SESSION_REPLACED', 'UNAUTHENTICATED']);
    }
}
