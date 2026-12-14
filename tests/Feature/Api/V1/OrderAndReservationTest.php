<?php

namespace Tests\Feature\Api\V1;

use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\StockReservation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderAndReservationTest extends TestCase
{
    use RefreshDatabase;

    private function createProduct(array $overrides = []): Product
    {
        $product = new Product();
        $product->forceFill(array_merge([
            'item_code' => 'KT-ORD-'.strtoupper(substr(uniqid(), -5)),
            'name' => 'Mainan Pesanan',
            'normalized_name' => 'mainan pesanan',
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
        ], $overrides));
        $product->save();

        return $product->refresh();
    }

    public function test_draft_does_not_reserve_confirm_reserves_and_second_sales_is_blocked(): void
    {
        $sales1 = User::factory()->sales()->create(['name' => 'Sales Satu']);
        $sales2 = User::factory()->sales()->create(['name' => 'Sales Dua']);
        $token1 = $sales1->createToken('s1')->plainTextToken;
        $token2 = $sales2->createToken('s2')->plainTextToken;

        $customer = Customer::query()->create([
            'name' => 'Toko Langganan A',
            'normalized_name' => 'toko langganan a',
            'is_active' => true,
            'version' => 1,
        ]);

        $product = $this->createProduct(['item_code' => 'KT-RES-01', 'sellable_stock' => 10]);

        // 1. Draft does NOT reserve stock
        $draft1 = $this->withToken($token1)
            ->postJson('/api/v1/orders', [
                'idempotency_key' => 'ord-draft-s1-001',
                'customer_id' => $customer->id,
                'items' => [
                    ['product_id' => $product->id, 'input_quantity' => 6, 'input_unit' => 'pcs'],
                ],
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.order.status', 'draft')
            ->assertJsonPath('data.order.total_amount', '60000.00');

        $order1Id = (int) $draft1->json('data.order.id');
        $this->assertSame(0, $product->fresh()->reserved_stock);

        // 2. Confirm 6 of 10 -> sellable 10, reserved 6, available 4
        $confirm1 = $this->withToken($token1)
            ->postJson("/api/v1/orders/{$order1Id}/confirm", [
                'idempotency_key' => 'ord-confirm-s1-001',
                'version' => 1,
            ])
            ->assertOk()
            ->assertJsonPath('data.order.status', 'confirmed')
            ->assertJsonPath('data.idempotent_replay', false);

        // Replay confirm does not double book
        $this->withToken($token1)
            ->postJson("/api/v1/orders/{$order1Id}/confirm", [
                'idempotency_key' => 'ord-confirm-s1-001',
                'version' => 1,
            ])
            ->assertOk()
            ->assertJsonPath('data.idempotent_replay', true);

        $product->refresh();
        $this->assertSame(10, $product->sellable_stock);
        $this->assertSame(6, $product->reserved_stock);
        $this->assertSame(4, $product->availableStock());

        // 3. Sales 2 requests 5 -> draft ok, confirm rejected (available is 4)
        $this->app['auth']->forgetGuards();
        $draft2 = $this->withToken($token2)
            ->postJson('/api/v1/orders', [
                'idempotency_key' => 'ord-draft-s2-001',
                'customer_name' => 'Pembeli Manual',
                'items' => [
                    ['product_id' => $product->id, 'input_quantity' => 5, 'input_unit' => 'pcs'],
                ],
            ])
            ->assertStatus(201);

        $order2Id = (int) $draft2->json('data.order.id');
        $this->withToken($token2)
            ->postJson("/api/v1/orders/{$order2Id}/confirm", [
                'idempotency_key' => 'ord-confirm-s2-001',
                'version' => 1,
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INSUFFICIENT_AVAILABLE_STOCK')
            ->assertJsonPath('error.details.available_stock', 4);

        // Sales 2 cannot view Sales 1's order details (IDOR protection)
        $this->withToken($token2)
            ->getJson("/api/v1/orders/{$order1Id}")
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN');

        // Sales 2 can view booking summary (sales_name & reserved_pieces ONLY, no customer/prices)
        $this->withToken($token2)
            ->getJson("/api/v1/products/{$product->id}/bookings")
            ->assertOk()
            ->assertJsonPath('data.product.sellable_stock', 10)
            ->assertJsonPath('data.product.reserved_stock', 6)
            ->assertJsonPath('data.product.available_stock', 4)
            ->assertJsonPath('data.bookings.0.sales_name', 'Sales Satu')
            ->assertJsonPath('data.bookings.0.reserved_pieces', 6)
            ->assertJsonMissingPath('data.bookings.0.customer_name')
            ->assertJsonMissingPath('data.bookings.0.order_id');
    }

    public function test_multi_item_confirm_rollback_when_one_item_insufficient(): void
    {
        $sales = User::factory()->sales()->create();
        $token = $sales->createToken('s1')->plainTextToken;

        $p1 = $this->createProduct(['item_code' => 'KT-MI-1', 'sellable_stock' => 20]);
        $p2 = $this->createProduct(['item_code' => 'KT-MI-2', 'sellable_stock' => 2]);

        $draft = $this->withToken($token)
            ->postJson('/api/v1/orders', [
                'idempotency_key' => 'mi-draft-001',
                'customer_name' => 'Toko Multi',
                'items' => [
                    ['product_id' => $p1->id, 'input_quantity' => 5, 'input_unit' => 'pcs'],
                    ['product_id' => $p2->id, 'input_quantity' => 5, 'input_unit' => 'pcs'],
                ],
            ])
            ->assertStatus(201);

        $orderId = (int) $draft->json('data.order.id');

        $this->withToken($token)
            ->postJson("/api/v1/orders/{$orderId}/confirm", [
                'idempotency_key' => 'mi-confirm-001',
                'version' => 1,
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INSUFFICIENT_AVAILABLE_STOCK');

        // p1 must NOT remain reserved
        $this->assertSame(0, $p1->fresh()->reserved_stock);
        $this->assertSame(0, StockReservation::query()->count());
        $this->assertSame(Order::STATUS_DRAFT, Order::query()->findOrFail($orderId)->status);
    }

    public function test_price_or_box_change_before_confirm_triggers_conflict_and_confirmed_snapshot_is_immutable(): void
    {
        $sales = User::factory()->sales()->create();
        $admin = User::factory()->administrator()->create();
        $salesToken = $sales->createToken('s1')->plainTextToken;
        $adminToken = $admin->createToken('a1')->plainTextToken;

        $product = $this->createProduct([
            'item_code' => 'KT-SNAP-01',
            'pieces_per_box' => 10,
            'selling_price_piece' => '10000.00',
            'selling_price_box' => '95000.00',
            'sellable_stock' => 50,
        ]);

        $draft = $this->withToken($salesToken)
            ->postJson('/api/v1/orders', [
                'idempotency_key' => 'snap-draft-001',
                'customer_name' => 'Manual Snap',
                'items' => [
                    ['product_id' => $product->id, 'input_quantity' => 1, 'input_unit' => 'box'],
                ],
            ])
            ->assertStatus(201);
        $orderId = (int) $draft->json('data.order.id');

        // Admin changes master price before sales confirms
        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)
            ->patchJson("/api/v1/admin/products/{$product->id}", [
                'version' => 1,
                'selling_price_box' => '98000.00',
            ])
            ->assertOk();

        // Confirm detects price change and returns 409 ORDER_SNAPSHOT_CONFLICT
        $this->app['auth']->forgetGuards();
        $this->withToken($salesToken)
            ->postJson("/api/v1/orders/{$orderId}/confirm", [
                'idempotency_key' => 'snap-confirm-001',
                'version' => 1,
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'ORDER_SNAPSHOT_CONFLICT')
            ->assertJsonPath('error.details.changes.0.current_unit_price', '98000.00');

        // Sales updates draft (gets new master price) then confirms
        $this->withToken($salesToken)
            ->patchJson("/api/v1/orders/{$orderId}", [
                'version' => 1,
                'customer_name' => 'Manual Snap',
                'items' => [
                    ['product_id' => $product->id, 'input_quantity' => 1, 'input_unit' => 'box'],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.order.total_amount', '98000.00');

        $this->withToken($salesToken)
            ->postJson("/api/v1/orders/{$orderId}/confirm", [
                'idempotency_key' => 'snap-confirm-002',
                'version' => 2,
            ])
            ->assertOk()
            ->assertJsonPath('data.order.status', 'confirmed');

        // Master price changes AFTER confirm -> confirmed order snapshot does NOT change
        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)
            ->patchJson("/api/v1/admin/products/{$product->id}", [
                'version' => 2,
                'selling_price_box' => '120000.00',
            ])
            ->assertOk();

        $this->assertSame('98000.00', (string) Order::query()->findOrFail($orderId)->total_amount);
    }

    public function test_admin_revise_own_booking_not_double_counted_and_cancel_releases_once(): void
    {
        $sales = User::factory()->sales()->create(['name' => 'Sales Originator']);
        $admin = User::factory()->administrator()->create(['name' => 'Admin Reviser']);
        $salesToken = $sales->createToken('s1')->plainTextToken;
        $adminToken = $admin->createToken('a1')->plainTextToken;

        $p1 = $this->createProduct(['item_code' => 'KT-REV-1', 'sellable_stock' => 10, 'selling_price_piece' => '10000.00']);
        $p2 = $this->createProduct(['item_code' => 'KT-REV-2', 'sellable_stock' => 10, 'selling_price_piece' => '20000.00']);

        $draft = $this->withToken($salesToken)
            ->postJson('/api/v1/orders', [
                'idempotency_key' => 'rev-draft-001',
                'customer_name' => 'Customer Awal',
                'items' => [
                    ['product_id' => $p1->id, 'input_quantity' => 6, 'input_unit' => 'pcs'],
                ],
            ])
            ->assertStatus(201);
        $orderId = (int) $draft->json('data.order.id');

        $this->withToken($salesToken)
            ->postJson("/api/v1/orders/{$orderId}/confirm", [
                'idempotency_key' => 'rev-confirm-001',
                'version' => 1,
            ])
            ->assertOk();

        // Sales cannot edit confirmed order
        $this->withToken($salesToken)
            ->patchJson("/api/v1/orders/{$orderId}", [
                'version' => 2,
                'items' => [['product_id' => $p1->id, 'input_quantity' => 5, 'input_unit' => 'pcs']],
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_ORDER_STATUS');

        // Admin revises p1 from 6 -> 9 (available excluding self is 10, NOT 4!) and adds p2 (qty 3)
        // Even if master price of p1 changed, unchanged line p1 preserves snapshot 10000.00
        $p1->selling_price_piece = '15000.00';
        $p1->save();

        $this->app['auth']->forgetGuards();
        $revised = $this->withToken($adminToken)
            ->patchJson("/api/v1/admin/orders/{$orderId}", [
                'idempotency_key' => 'rev-admin-001',
                'version' => 2,
                'reason' => 'Tambah qty dan tambah item',
                'items' => [
                    ['product_id' => $p1->id, 'input_quantity' => 9, 'input_unit' => 'pcs'],
                    ['product_id' => $p2->id, 'input_quantity' => 3, 'input_unit' => 'pcs'],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.order.owner.id', $sales->id)
            ->assertJsonPath('data.order.total_amount', '150000.00')
            ->assertJsonPath('data.order.version', 3);

        $this->assertSame(9, $p1->fresh()->reserved_stock);
        $this->assertSame(3, $p2->fresh()->reserved_stock);

        // Logout & deactivate sales -> booking MUST remain active!
        $sales->is_active = false;
        $sales->save();
        $sales->tokens()->delete();

        $this->assertSame(9, $p1->fresh()->reserved_stock);
        $this->assertSame(3, $p2->fresh()->reserved_stock);

        // Admin cancels confirmed order -> releases booking exactly once
        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/orders/{$orderId}/cancel", [
                'idempotency_key' => 'rev-cancel-001',
                'version' => 3,
                'reason' => 'Dibatalkan pelanggan',
            ])
            ->assertOk()
            ->assertJsonPath('data.order.status', 'cancelled');

        // Replay cancel does not release again or error
        $this->withToken($adminToken)
            ->postJson("/api/v1/admin/orders/{$orderId}/cancel", [
                'idempotency_key' => 'rev-cancel-001',
                'version' => 3,
                'reason' => 'Dibatalkan pelanggan',
            ])
            ->assertOk()
            ->assertJsonPath('data.idempotent_replay', true);

        $this->assertSame(0, $p1->fresh()->reserved_stock);
        $this->assertSame(0, $p2->fresh()->reserved_stock);
    }

    public function test_inventory_operations_and_hard_delete_respect_reserved_stock_and_orders(): void
    {
        $sales = User::factory()->sales()->create();
        $admin = User::factory()->administrator()->create();
        $salesToken = $sales->createToken('s1')->plainTextToken;
        $adminToken = $admin->createToken('a1')->plainTextToken;

        $product = $this->createProduct(['item_code' => 'KT-INT-01', 'sellable_stock' => 10]);

        $draft = $this->withToken($salesToken)
            ->postJson('/api/v1/orders', [
                'idempotency_key' => 'int-draft-001',
                'customer_name' => 'Integrasi',
                'items' => [['product_id' => $product->id, 'input_quantity' => 6, 'input_unit' => 'pcs']],
            ])
            ->assertStatus(201);

        $this->withToken($salesToken)
            ->postJson('/api/v1/orders/'.$draft->json('data.order.id').'/confirm', [
                'idempotency_key' => 'int-confirm-001',
                'version' => 1,
            ])
            ->assertOk();

        // Mark unsellable 5 (available is 4) -> rejected
        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/operations/mark-unsellable', [
                'idempotency_key' => 'int-mark-001',
                'product_id' => $product->id,
                'input_quantity' => 5,
                'input_unit' => 'pcs',
                'reason' => 'Rusak',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INSUFFICIENT_STOCK');

        // Adjust sellable to 5 (< reserved 6) -> rejected with exact message
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/operations/adjust', [
                'idempotency_key' => 'int-adj-001',
                'product_id' => $product->id,
                'stock_bucket' => 'sellable',
                'counted_physical_qty' => 5,
                'expected_version' => 1,
                'expected_system_balance' => 10,
                'reason' => 'Opname',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'ADJUSTMENT_BELOW_RESERVED_STOCK')
            ->assertJsonPath('error.message', 'Selesaikan atau revisi booking terkait terlebih dahulu.');

        // Restock +5 adds sellable (15) without changing reserved (6)
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/restock', [
                'idempotency_key' => 'int-restock-001',
                'items' => [
                    ['product_id' => $product->id, 'input_quantity' => 5, 'input_unit' => 'pcs', 'unit_cost_piece' => '6000.00'],
                ],
            ])
            ->assertStatus(201);

        $product->refresh();
        $this->assertSame(15, $product->sellable_stock);
        $this->assertSame(6, $product->reserved_stock);
        $this->assertSame(9, $product->availableStock());

        // Hard delete blocked by order/reservation reference
        $this->withToken($adminToken)
            ->deleteJson("/api/v1/admin/products/{$product->id}", ['version' => $product->version])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'PRODUCT_DELETE_BLOCKED');
    }
}
