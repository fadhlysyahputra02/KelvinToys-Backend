<?php

namespace Tests\Feature\Api\V1;

use App\Models\AuditLog;
use App\Models\Product;
use App\Models\ProductCostHistory;
use App\Models\StockMovement;
use App\Models\StockReceipt;
use App\Models\User;
use App\Services\UnifiedProductService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class UnifiedProductTest extends TestCase
{
    use RefreshDatabase;

    private function createAdminToken(): array
    {
        $admin = User::factory()->administrator()->create();
        $token = $admin->createToken('admin-device')->plainTextToken;

        return [$admin, $token];
    }

    private function createSalesToken(): array
    {
        $sales = User::factory()->sales()->create();
        $token = $sales->createToken('sales-device')->plainTextToken;

        return [$sales, $token];
    }

    public function test_case_a_create_without_cost_or_initial_stock(): void
    {
        [, $adminToken] = $this->createAdminToken();

        $res = $this->withToken($adminToken)
            ->postJson('/api/v1/admin/products/unified', [
                'idempotency_key' => 'uni-case-a-001',
                'item_code' => ' kt-uni-a ',
                'name' => 'Balon Warna',
                'pieces_per_box' => 100,
                'selling_price_piece' => '1000.00',
                'selling_price_box' => '90000.00',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.idempotent_replay', false)
            ->assertJsonPath('data.product.item_code', 'KT-UNI-A')
            ->assertJsonPath('data.product.sellable_stock', 0)
            ->assertJsonPath('data.product.latest_cost_piece', null)
            ->assertJsonPath('data.product.has_stock_history', false)
            ->assertJsonPath('data.receipt', null);

        $this->assertSame(0, StockReceipt::query()->count());
        $this->assertSame(0, StockMovement::query()->count());
        $this->assertSame(0, ProductCostHistory::query()->count());
        $this->assertSame(1, AuditLog::query()->where('entity_id', $res->json('data.product.id'))->count());
    }

    public function test_case_b_create_with_cost_without_stock_remains_eligible_for_initial_stock(): void
    {
        [, $adminToken] = $this->createAdminToken();

        $res = $this->withToken($adminToken)
            ->postJson('/api/v1/admin/products/unified', [
                'idempotency_key' => 'uni-case-b-001',
                'item_code' => 'KT-UNI-B',
                'name' => 'Gasing Kayu',
                'pieces_per_box' => 20,
                'selling_price_piece' => '12000.00',
                'selling_price_box' => '220000.00',
                'latest_cost_piece' => '8000.00',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.product.sellable_stock', 0)
            ->assertJsonPath('data.product.latest_cost_piece', '8000.00')
            ->assertJsonPath('data.product.has_stock_history', false)
            ->assertJsonPath('data.receipt', null);

        $productId = (int) $res->json('data.product.id');

        $this->assertSame(0, StockReceipt::query()->count());
        $this->assertSame(0, StockMovement::query()->count());
        $this->assertSame(1, ProductCostHistory::query()->where('product_id', $productId)->count());

        // Product that only has cost history is still eligible for initial-stock later
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/initial-stock', [
                'idempotency_key' => 'uni-case-b-init-later',
                'items' => [
                    [
                        'product_id' => $productId,
                        'input_quantity' => 15,
                        'input_unit' => 'pcs',
                        'unit_cost_piece' => '8000.00',
                    ],
                ],
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.receipt.items.0.total_pieces', 15);

        $this->assertSame(15, Product::query()->findOrFail($productId)->sellable_stock);
        $this->assertTrue(Product::query()->findOrFail($productId)->has_stock_history);
    }

    public function test_case_c_create_with_initial_stock_pcs_and_box_and_immutable_historical_snapshot(): void
    {
        [, $adminToken] = $this->createAdminToken();

        // PCS
        $pcsRes = $this->withToken($adminToken)
            ->postJson('/api/v1/admin/products/unified', [
                'idempotency_key' => 'uni-case-c-pcs-001',
                'item_code' => 'KT-UNI-CPCS',
                'name' => 'Kelereng Kaca',
                'pieces_per_box' => 50,
                'selling_price_piece' => '500.00',
                'selling_price_box' => '24000.00',
                'latest_cost_piece' => '300.00',
                'initial_stock' => [
                    'input_quantity' => 30,
                    'input_unit' => 'pcs',
                    'notes' => 'Stok awal pcs',
                ],
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.product.sellable_stock', 30)
            ->assertJsonPath('data.product.latest_cost_piece', '300.00')
            ->assertJsonPath('data.product.has_stock_history', true)
            ->assertJsonPath('data.receipt.type', 'initial_stock')
            ->assertJsonPath('data.receipt.items.0.total_pieces', 30)
            ->assertJsonPath('data.receipt.items.0.line_total_cost', '9000.00');

        $this->assertNotNull($pcsRes->json('data.receipt.id'));

        // BOX
        $boxRes = $this->withToken($adminToken)
            ->postJson('/api/v1/admin/products/unified', [
                'idempotency_key' => 'uni-case-c-box-001',
                'item_code' => 'KT-UNI-CBOX',
                'name' => 'Mobil Miniatur',
                'pieces_per_box' => 12,
                'selling_price_piece' => '25000.00',
                'selling_price_box' => '280000.00',
                'latest_cost_piece' => '18000.00',
                'initial_stock' => [
                    'input_quantity' => 2,
                    'input_unit' => 'box',
                    'notes' => 'Stok awal dus',
                ],
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.product.sellable_stock', 24)
            ->assertJsonPath('data.receipt.items.0.snapshot_pieces_per_box', 12)
            ->assertJsonPath('data.receipt.items.0.total_pieces', 24)
            ->assertJsonPath('data.receipt.items.0.line_total_cost', '432000.00');

        $boxProductId = (int) $boxRes->json('data.product.id');
        $boxReceiptId = (int) $boxRes->json('data.receipt.id');

        // Changing pieces_per_box later does NOT change sellable_stock or historical receipt snapshot
        $this->withToken($adminToken)
            ->patchJson("/api/v1/admin/products/{$boxProductId}", [
                'version' => 1,
                'pieces_per_box' => 24,
                'acknowledge_below_cost' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.product.pieces_per_box', 24);

        $this->assertSame(24, Product::query()->findOrFail($boxProductId)->sellable_stock);
        $this->withToken($adminToken)
            ->getJson("/api/v1/admin/inventory/receipts/{$boxReceiptId}")
            ->assertOk()
            ->assertJsonPath('data.receipt.items.0.snapshot_pieces_per_box', 12)
            ->assertJsonPath('data.receipt.items.0.total_pieces', 24);
    }

    public function test_warnings_leave_no_partial_data_and_allow_confirmed_resubmit_and_replay(): void
    {
        [, $adminToken] = $this->createAdminToken();

        Product::query()->create([
            'item_code' => 'KT-EX-01',
            'name' => 'Robot Tempur',
            'normalized_name' => 'robot tempur',
            'pieces_per_box' => 10,
            'selling_price_piece' => '20000.00',
            'selling_price_box' => '190000.00',
            'is_active' => true,
            'version' => 1,
        ]);

        $key = 'uni-warn-flow-001';
        $payload = [
            'idempotency_key' => $key,
            'item_code' => 'KT-UNI-WARN',
            'name' => 'Robot Tempur Mega',
            'pieces_per_box' => 10,
            'selling_price_piece' => '15000.00',
            'selling_price_box' => '145000.00',
            'latest_cost_piece' => '18000.00',
            'initial_stock' => [
                'input_quantity' => 5,
                'input_unit' => 'pcs',
            ],
        ];

        // 1. Similar name warning first -> no product/receipt created
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/products/unified', $payload)
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'SIMILAR_NAME_CONFIRMATION_REQUIRED');

        $this->assertSame(1, Product::query()->count());
        $this->assertSame(0, StockReceipt::query()->count());

        // 2. Acknowledge similar name -> hits BELOW_COST_CONFIRMATION_REQUIRED -> still no partial data
        $payloadStep2 = array_merge($payload, ['acknowledge_similar_name' => true]);
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/products/unified', $payloadStep2)
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'BELOW_COST_CONFIRMATION_REQUIRED');

        $this->assertSame(1, Product::query()->count());
        $this->assertSame(0, StockReceipt::query()->count());

        // 3. Acknowledge both -> succeeds (201)
        $payloadConfirmed = array_merge($payloadStep2, ['acknowledge_below_cost' => true]);
        $first = $this->withToken($adminToken)
            ->postJson('/api/v1/admin/products/unified', $payloadConfirmed)
            ->assertStatus(201)
            ->assertJsonPath('data.idempotent_replay', false)
            ->assertJsonPath('data.product.sellable_stock', 5);

        $this->assertSame(2, Product::query()->count());
        $this->assertSame(1, StockReceipt::query()->count());

        // 4. Replay with same key & same business payload returns 200 BEFORE unique item_code check rejects it
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/products/unified', $payloadConfirmed)
            ->assertOk()
            ->assertJsonPath('data.idempotent_replay', true)
            ->assertJsonPath('data.product.id', $first->json('data.product.id'))
            ->assertJsonPath('data.receipt.id', $first->json('data.receipt.id'));

        $this->assertSame(2, Product::query()->count());
        $this->assertSame(1, StockReceipt::query()->count());

        // 5. Same key + different business payload -> 409 IDEMPOTENCY_CONFLICT
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/products/unified', array_merge($payloadConfirmed, [
                'name' => 'Robot Tempur Berbeda',
            ]))
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');

        // 6. Same item_code + different key -> 422 VALIDATION_ERROR
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/products/unified', array_merge($payloadConfirmed, [
                'idempotency_key' => 'uni-warn-flow-different-key',
            ]))
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');
    }

    public function test_full_rollback_if_write_fails_mid_transaction(): void
    {
        [$admin] = $this->createAdminToken();

        // Simulate failure during StockReceipt creation inside UnifiedProductService
        DB::listen(function ($query): void {
            if (str_contains($query->sql, 'insert into `stock_receipts`') || str_contains($query->sql, 'insert into "stock_receipts"')) {
                throw new \RuntimeException('Simulated DB write failure on stock_receipts');
            }
        });

        try {
            app(UnifiedProductService::class)->create(
                idempotencyKey: 'uni-rollback-001',
                data: [
                    'item_code' => 'KT-ROLLBACK',
                    'name' => 'Produk Rollback',
                    'pieces_per_box' => 10,
                    'selling_price_piece' => '10000.00',
                    'selling_price_box' => '95000.00',
                    'latest_cost_piece' => '5000.00',
                    'initial_stock' => [
                        'input_quantity' => 5,
                        'input_unit' => 'pcs',
                    ],
                ],
                acknowledgeSimilarName: false,
                acknowledgeZeroCost: false,
                acknowledgeBelowCost: false,
                actor: $admin,
            );
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Simulated DB write failure on stock_receipts', $e->getMessage());
        }

        $this->assertSame(0, Product::query()->where('item_code', 'KT-ROLLBACK')->count());
        $this->assertSame(0, StockReceipt::query()->count());
        $this->assertSame(0, StockMovement::query()->count());
        $this->assertSame(0, ProductCostHistory::query()->count());
    }

    public function test_sales_rejected_on_unified_create_and_edit_product_rejects_direct_stock_or_cost(): void
    {
        [, $adminToken] = $this->createAdminToken();
        [, $salesToken] = $this->createSalesToken();

        $this->withToken($salesToken)
            ->postJson('/api/v1/admin/products/unified', [
                'idempotency_key' => 'sales-blocked-001',
                'item_code' => 'KT-BLOCK',
                'name' => 'Blocked',
                'pieces_per_box' => 10,
                'selling_price_piece' => '1000.00',
                'selling_price_box' => '9000.00',
            ])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN');

        $product = Product::query()->create([
            'item_code' => 'KT-GUARD-01',
            'name' => 'Guard Product',
            'normalized_name' => 'guard product',
            'pieces_per_box' => 10,
            'selling_price_piece' => '10000.00',
            'selling_price_box' => '90000.00',
            'is_active' => true,
            'version' => 1,
        ]);

        // Direct stock or cost fields on PATCH /admin/products/{id} must be rejected explicitly (422), not silently ignored
        $this->app['auth']->forgetGuards();
        foreach (['sellable_stock' => 999, 'stock' => 999, 'latest_cost_piece' => '1000.00', 'has_stock_history' => true] as $field => $value) {
            $this->withToken($adminToken)
                ->patchJson("/api/v1/admin/products/{$product->id}", [
                    'version' => 1,
                    $field => $value,
                ])
                ->assertStatus(422)
                ->assertJsonPath('error.code', 'VALIDATION_ERROR');
        }
    }
}
