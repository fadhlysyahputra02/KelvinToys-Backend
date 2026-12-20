<?php

namespace Tests\Feature\Api\V1;

use App\Events\InventoryAvailabilityChanged;
use App\Models\Order;
use App\Models\Product;
use App\Models\StockHold;
use App\Models\StockReservation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DraftHoldAndRealtimeTest extends TestCase
{
    use RefreshDatabase;

    private function createProduct(array $overrides = []): Product
    {
        $product = new Product();
        $product->forceFill(array_merge([
            'item_code' => 'KT-LH-'.strtoupper(substr(uniqid(), -5)),
            'name' => 'Mainan Live Hold',
            'normalized_name' => 'mainan live hold',
            'pieces_per_box' => 10,
            'selling_price_piece' => '10000.00',
            'selling_price_box' => '95000.00',
            'sellable_stock' => 10,
            'reserved_stock' => 0,
            'unsellable_stock' => 0,
            'latest_cost_piece' => '6000.00',
            'has_stock_history' => true,
            'is_active' => true,
            'version' => 1,
            'inventory_revision' => 1,
        ], $overrides));
        $product->save();

        return $product->refresh();
    }

    public function test_draft_hold_acquire_update_remove_own_capacity_and_stale_rejection(): void
    {
        $sales1 = User::factory()->sales()->create(['name' => 'Sales Hold 1']);
        $sales2 = User::factory()->sales()->create(['name' => 'Sales Hold 2']);
        $token1 = $sales1->createToken('s1')->plainTextToken;
        $token2 = $sales2->createToken('s2')->plainTextToken;

        $product = $this->createProduct(['item_code' => 'KT-LH-01', 'sellable_stock' => 10]);

        // Create empty draft shell once (no customer yet)
        $draft1Res = $this->withToken($token1)
            ->postJson('/api/v1/orders', ['idempotency_key' => 'lh-d1-create'])
            ->assertStatus(201);
        $draft1Id = (int) $draft1Res->json('data.order.id');

        // Hold 6 from 10 -> sellable 10, temp 6, available 4
        $hold6 = $this->withToken($token1)
            ->putJson("/api/v1/orders/{$draft1Id}/hold-line", [
                'idempotency_key' => 'lh-d1-put-6',
                'version' => 1,
                'product_id' => $product->id,
                'input_quantity' => 6,
                'input_unit' => 'pcs',
            ])
            ->assertOk()
            ->assertJsonPath('data.hold.held_pieces', 6)
            ->assertJsonPath('data.order.version', 2)
            ->assertJsonPath('data.order.hold_revision', 2);

        $this->withToken($token1)
            ->getJson("/api/v1/inventory/products/{$product->id}")
            ->assertOk()
            ->assertJsonPath('data.product.sellable_stock', 10)
            ->assertJsonPath('data.product.temp_reserved_stock', 6)
            ->assertJsonPath('data.product.available_stock', 4);

        // Sales 2 tries to hold 5 -> rejected, accepted state for draft1 untouched
        $this->app['auth']->forgetGuards();
        $draft2Res = $this->withToken($token2)
            ->postJson('/api/v1/orders', ['idempotency_key' => 'lh-d2-create'])
            ->assertStatus(201);
        $draft2Id = (int) $draft2Res->json('data.order.id');

        $this->withToken($token2)
            ->putJson("/api/v1/orders/{$draft2Id}/hold-line", [
                'idempotency_key' => 'lh-d2-put-5',
                'version' => 1,
                'product_id' => $product->id,
                'input_quantity' => 5,
                'input_unit' => 'pcs',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INSUFFICIENT_AVAILABLE_STOCK')
            ->assertJsonPath('error.details.max_available_pieces', 4);

        // Sales 1 cannot edit Sales 2's draft
        $this->app['auth']->forgetGuards();
        $this->withToken($token1)
            ->putJson("/api/v1/orders/{$draft2Id}/hold-line", [
                'idempotency_key' => 'lh-idor-001',
                'version' => 1,
                'product_id' => $product->id,
                'input_quantity' => 1,
                'input_unit' => 'pcs',
            ])
            ->assertStatus(403);

        // Sales 1 increases own draft1 from 6 -> 8 (own capacity is 10, so 8 <= 10 succeeds!)
        $this->withToken($token1)
            ->putJson("/api/v1/orders/{$draft1Id}/hold-line", [
                'idempotency_key' => 'lh-d1-put-8',
                'version' => 2,
                'product_id' => $product->id,
                'input_quantity' => 8,
                'input_unit' => 'pcs',
            ])
            ->assertOk()
            ->assertJsonPath('data.hold.held_pieces', 8)
            ->assertJsonPath('data.order.version', 3);

        // Insufficient increase (8 -> 11) preserves accepted hold of 8
        $this->withToken($token1)
            ->putJson("/api/v1/orders/{$draft1Id}/hold-line", [
                'idempotency_key' => 'lh-d1-put-11',
                'version' => 3,
                'product_id' => $product->id,
                'input_quantity' => 11,
                'input_unit' => 'pcs',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INSUFFICIENT_AVAILABLE_STOCK')
            ->assertJsonPath('error.details.accepted_hold.held_pieces', 8);

        // Stale version (version=2) rejected with 409 VERSION_CONFLICT
        $this->withToken($token1)
            ->putJson("/api/v1/orders/{$draft1Id}/hold-line", [
                'idempotency_key' => 'lh-d1-stale',
                'version' => 2,
                'product_id' => $product->id,
                'input_quantity' => 1,
                'input_unit' => 'pcs',
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'VERSION_CONFLICT');

        // Another draft by the SAME sales1 reduces available (2 available left)
        $draft1bRes = $this->withToken($token1)
            ->postJson('/api/v1/orders', ['idempotency_key' => 'lh-d1b-create'])
            ->assertStatus(201);
        $draft1bId = (int) $draft1bRes->json('data.order.id');

        $this->withToken($token1)
            ->putJson("/api/v1/orders/{$draft1bId}/hold-line", [
                'idempotency_key' => 'lh-d1b-put-3',
                'version' => 1,
                'product_id' => $product->id,
                'input_quantity' => 3,
                'input_unit' => 'pcs',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.details.max_available_pieces', 2);

        // Update 8 -> 3 releases 5 (available becomes 7)
        $this->withToken($token1)
            ->putJson("/api/v1/orders/{$draft1Id}/hold-line", [
                'idempotency_key' => 'lh-d1-put-3',
                'version' => 3,
                'product_id' => $product->id,
                'input_quantity' => 3,
                'input_unit' => 'pcs',
            ])
            ->assertOk()
            ->assertJsonPath('data.hold.held_pieces', 3);

        $this->assertSame(7, $product->fresh()->availableStock());

        // Remove line (input_quantity: 0) releases hold completely
        $this->withToken($token1)
            ->putJson("/api/v1/orders/{$draft1Id}/hold-line", [
                'idempotency_key' => 'lh-d1-put-0',
                'version' => 4,
                'product_id' => $product->id,
                'input_quantity' => 0,
                'input_unit' => 'pcs',
            ])
            ->assertOk()
            ->assertJsonPath('data.hold', null);

        $this->assertSame(10, $product->fresh()->availableStock());
    }

    public function test_expiry_heartbeat_reacquire_delayed_release_and_confirm_transition(): void
    {
        $sales = User::factory()->sales()->create([
            'username' => 'sales_hb',
            'password' => Hash::make('SecretPass123!'),
        ]);
        $login1 = $this->postJson('/api/v1/auth/mobile/login', [
            'username' => 'sales_hb',
            'password' => 'SecretPass123!',
        ])->assertOk();
        $token1 = (string) $login1->json('data.token');

        $product = $this->createProduct(['item_code' => 'KT-LH-EXP', 'sellable_stock' => 10]);

        $draft = $this->withToken($token1)
            ->postJson('/api/v1/orders', [
                'idempotency_key' => 'exp-d1-create',
                'customer_name' => 'Toko Expiry',
            ])
            ->assertStatus(201);
        $orderId = (int) $draft->json('data.order.id');

        $this->withToken($token1)
            ->putJson("/api/v1/orders/{$orderId}/hold-line", [
                'idempotency_key' => 'exp-d1-put-6',
                'version' => 1,
                'product_id' => $product->id,
                'input_quantity' => 6,
                'input_unit' => 'pcs',
            ])
            ->assertOk();

        // Heartbeat extends active hold WITHOUT bumping version or hold_revision
        $hbRes = $this->withToken($token1)
            ->postJson("/api/v1/orders/{$orderId}/hold/heartbeat")
            ->assertOk()
            ->assertJsonPath('data.active_holds_count', 1);

        $this->assertSame(2, Order::query()->findOrFail($orderId)->version);
        $this->assertSame(2, Order::query()->findOrFail($orderId)->hold_revision);

        // Login kedua ditolak selama sesi pertama aktif; setelah
        // logout, sesi lama tidak bisa heartbeat dan login baru bisa.
        // (Header Authorization perangkat pertama dibersihkan agar
        // login ini benar-benar dari perangkat lain.)
        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $this->postJson('/api/v1/auth/mobile/login', [
            'username' => 'sales_hb',
            'password' => 'SecretPass123!',
        ])->assertStatus(409)
            ->assertJsonPath('error.code', 'SALES_ALREADY_LOGGED_IN');

        $this->app['auth']->forgetGuards();
        $this->withToken($token1)->postJson('/api/v1/auth/logout')->assertOk();

        $this->app['auth']->forgetGuards();
        $login2 = $this->postJson('/api/v1/auth/mobile/login', [
            'username' => 'sales_hb',
            'password' => 'SecretPass123!',
        ])->assertOk();
        $token2 = (string) $login2->json('data.token');

        $this->app['auth']->forgetGuards();
        $this->withToken($token1)
            ->postJson("/api/v1/orders/{$orderId}/hold/heartbeat")
            ->assertStatus(401);

        // Simulate hold expiry without running cleanup command
        StockHold::query()->where('order_id', $orderId)->update([
            'expires_at' => now()->subSeconds(5),
        ]);

        // Expired hold does NOT reduce available_stock even before cleanup runs!
        $this->assertSame(10, $product->fresh()->availableStock());

        // Heartbeat does NOT resurrect expired hold
        $this->app['auth']->forgetGuards();
        $this->withToken($token2)
            ->postJson("/api/v1/orders/{$orderId}/hold/heartbeat")
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'HOLD_EXPIRED');

        // Confirm with expired hold is rejected (409 HOLD_EXPIRED)
        $this->withToken($token2)
            ->postJson("/api/v1/orders/{$orderId}/confirm", [
                'idempotency_key' => 'exp-d1-confirm-fail',
                'version' => 2,
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'HOLD_EXPIRED');

        // Reacquire succeeds when stock is available (bumps version to 3, hold_revision to 3)
        $this->withToken($token2)
            ->postJson("/api/v1/orders/{$orderId}/hold/reacquire", [
                'idempotency_key' => 'exp-d1-reacquire',
                'version' => 2,
            ])
            ->assertOk()
            ->assertJsonPath('data.order.version', 3)
            ->assertJsonPath('data.order.hold_revision', 3);

        // Delayed release with stale hold_revision=2 is rejected (409 HOLD_REVISION_CONFLICT) without releasing hold_revision=3!
        $this->withToken($token2)
            ->postJson("/api/v1/orders/{$orderId}/hold/release", [
                'hold_revision' => 2,
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'HOLD_REVISION_CONFLICT');

        $this->assertSame(4, $product->fresh()->availableStock());

        // Confirm converts hold into confirmed reservation atomically (no double count!)
        $this->withToken($token2)
            ->postJson("/api/v1/orders/{$orderId}/confirm", [
                'idempotency_key' => 'exp-d1-confirm-ok',
                'version' => 3,
            ])
            ->assertOk()
            ->assertJsonPath('data.order.status', 'confirmed');

        $product->refresh();
        $this->assertSame(10, $product->sellable_stock);
        $this->assertSame(6, $product->reserved_stock);
        $this->assertSame(0, $product->activeTemporaryHeldStock());
        $this->assertSame(4, $product->availableStock());
        $this->assertSame(1, StockReservation::query()->where('order_id', $orderId)->where('status', 'active')->count());
        $this->assertSame(0, StockHold::query()->where('order_id', $orderId)->where('status', 'active')->count());
    }

    public function test_inventory_operations_and_cleanup_and_broadcasting_auth_and_safe_event(): void
    {
        Event::fake([InventoryAvailabilityChanged::class]);

        $sales = User::factory()->sales()->create();
        $admin = User::factory()->administrator()->create();
        $salesToken = $sales->createToken('s1')->plainTextToken;
        $adminToken = $admin->createToken('a1')->plainTextToken;

        $product = $this->createProduct(['item_code' => 'KT-LH-BC', 'sellable_stock' => 10]);

        $draft = $this->withToken($salesToken)
            ->postJson('/api/v1/orders', ['idempotency_key' => 'bc-d1-create'])
            ->assertStatus(201);
        $orderId = (int) $draft->json('data.order.id');

        $this->withToken($salesToken)
            ->putJson("/api/v1/orders/{$orderId}/hold-line", [
                'idempotency_key' => 'bc-d1-put-6',
                'version' => 1,
                'product_id' => $product->id,
                'input_quantity' => 6,
                'input_unit' => 'pcs',
            ])
            ->assertOk();

        // Event dispatched after commit with safe payload ONLY
        Event::assertDispatched(InventoryAvailabilityChanged::class, function (InventoryAvailabilityChanged $event) use ($product): bool {
            $payload = $event->broadcastWith();

            return $event->productId === $product->id
                && $event->reason === 'hold_updated'
                && array_keys($payload) === ['product_id', 'inventory_revision', 'reason', 'server_time']
                && ! array_key_exists('customer_name', $payload)
                && ! array_key_exists('latest_cost_piece', $payload);
        });

        // Inventory decrement & adjust respect active temporary holds
        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/operations/mark-unsellable', [
                'idempotency_key' => 'bc-mark-fail',
                'product_id' => $product->id,
                'input_quantity' => 5,
                'input_unit' => 'pcs',
                'reason' => 'Rusak',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INSUFFICIENT_STOCK');

        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/operations/adjust', [
                'idempotency_key' => 'bc-adj-fail',
                'product_id' => $product->id,
                'stock_bucket' => 'sellable',
                'counted_physical_qty' => 5,
                'expected_version' => 1,
                'expected_system_balance' => 10,
                'reason' => 'Opname',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'ADJUSTMENT_BELOW_RESERVED_STOCK');

        // Private channel auth rejects unauthenticated
        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $this->postJson('/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => 'private-store.'.$sales->store_id.'.inventory.updates',
        ])->assertStatus(401);

        // Private channel auth succeeds for active sales
        $this->withToken($salesToken)
            ->postJson('/broadcasting/auth', [
                'socket_id' => '1234.5678',
                'channel_name' => 'private-store.'.$sales->store_id.'.inventory.updates',
            ])
            ->assertOk();

        // Cleanup command expires past holds
        StockHold::query()->where('order_id', $orderId)->update([
            'expires_at' => now()->subMinute(),
        ]);

        $this->artisan('app:release-expired-holds')
            ->expectsOutputToContain('Released 1 expired holds.')
            ->assertSuccessful();

        $this->assertSame(
            StockHold::STATUS_EXPIRED,
            StockHold::query()->where('order_id', $orderId)->firstOrFail()->status
        );
    }

    public function test_broadcast_failure_after_commit_does_not_fail_committed_hold_mutation(): void
    {
        Event::listen(InventoryAvailabilityChanged::class, static function (): void {
            throw new \RuntimeException('Simulated Reverb connection refused');
        });

        $sales = User::factory()->sales()->create();
        $salesToken = $sales->createToken('s-bc-fail')->plainTextToken;
        $product = $this->createProduct(['item_code' => 'KT-BC-FAIL', 'sellable_stock' => 10]);

        $draft = $this->withToken($salesToken)
            ->postJson('/api/v1/orders', ['idempotency_key' => 'bc-fail-create'])
            ->assertStatus(201);
        $orderId = (int) $draft->json('data.order.id');

        $this->withToken($salesToken)
            ->putJson("/api/v1/orders/{$orderId}/hold-line", [
                'idempotency_key' => 'bc-fail-hold',
                'version' => 1,
                'product_id' => $product->id,
                'input_quantity' => 3,
                'input_unit' => 'pcs',
            ])
            ->assertOk()
            ->assertJsonPath('data.order.items.0.total_pieces', 3);

        $this->assertSame(
            3,
            (int) StockHold::query()->where('order_id', $orderId)->active()->sum('held_pieces')
        );
    }
}
