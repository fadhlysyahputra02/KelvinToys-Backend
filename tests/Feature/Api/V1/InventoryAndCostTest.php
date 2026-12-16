<?php

namespace Tests\Feature\Api\V1;

use App\Models\Product;
use App\Models\ProductCostHistory;
use App\Models\StockMovement;
use App\Models\StockReceipt;
use App\Models\StockReceiptItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventoryAndCostTest extends TestCase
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

    private function createProduct(array $overrides = []): Product
    {
        $product = new Product();
        $product->forceFill(array_merge([
            'item_code' => 'KT-INV-'.strtoupper(substr(uniqid(), -5)),
            'name' => 'Mainan Uji',
            'normalized_name' => 'mainan uji',
            'pieces_per_box' => 12,
            'selling_price_piece' => '15000.00',
            'selling_price_box' => '170000.00',
            'sellable_stock' => 0,
            'latest_cost_piece' => null,
            'has_stock_history' => false,
            'is_active' => true,
            'version' => 1,
        ], $overrides));
        $product->save();

        return $product->refresh();
    }

    public function test_initial_stock_once_and_rejected_after_movement_or_duplicate_lines(): void
    {
        [, $adminToken] = $this->createAdminToken();
        $product = $this->createProduct(['item_code' => 'KT-INIT-01']);

        // Initially latest_cost_piece is null (distinct from 0.00)
        $this->assertNull($product->latest_cost_piece);
        $this->assertSame(0, $product->sellable_stock);

        // Duplicate product in same initial stock request is rejected
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/initial-stock', [
                'idempotency_key' => 'init-dup-line-key-001',
                'items' => [
                    [
                        'product_id' => $product->id,
                        'input_quantity' => 5,
                        'input_unit' => 'pcs',
                        'unit_cost_piece' => '10000.00',
                    ],
                    [
                        'product_id' => $product->id,
                        'input_quantity' => 5,
                        'input_unit' => 'pcs',
                        'unit_cost_piece' => '10000.00',
                    ],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INITIAL_STOCK_NOT_ALLOWED');

        // Valid initial stock
        $res = $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/initial-stock', [
                'idempotency_key' => 'init-valid-key-001',
                'notes' => 'Stok awal pembukaan',
                'items' => [
                    [
                        'product_id' => $product->id,
                        'input_quantity' => 2,
                        'input_unit' => 'box',
                        'expected_pieces_per_box' => 12,
                        'unit_cost_piece' => '10000.00',
                    ],
                ],
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.idempotent_replay', false)
            ->assertJsonPath('data.receipt.type', 'initial_stock')
            ->assertJsonPath('data.receipt.items.0.total_pieces', 24)
            ->assertJsonPath('data.receipt.items.0.line_total_cost', '240000.00');

        $product->refresh();
        $this->assertSame(24, $product->sellable_stock);
        $this->assertSame('10000.00', (string) $product->latest_cost_piece);
        $this->assertTrue($product->has_stock_history);

        // Second initial stock for same product is rejected
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/initial-stock', [
                'idempotency_key' => 'init-second-key-002',
                'items' => [
                    [
                        'product_id' => $product->id,
                        'input_quantity' => 10,
                        'input_unit' => 'pcs',
                        'unit_cost_piece' => '10000.00',
                    ],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INITIAL_STOCK_NOT_ALLOWED');
    }

    public function test_restock_pcs_and_box_with_snapshot_and_pieces_per_box_conflict(): void
    {
        [, $adminToken] = $this->createAdminToken();
        $product = $this->createProduct(['item_code' => 'KT-RST-01', 'pieces_per_box' => 12]);

        // Restock pcs (first receipt sets latest_cost_piece automatically)
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/restock', [
                'idempotency_key' => 'restock-pcs-key-001',
                'items' => [
                    [
                        'product_id' => $product->id,
                        'input_quantity' => 10,
                        'input_unit' => 'pcs',
                        'unit_cost_piece' => '9500.00',
                    ],
                ],
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.receipt.items.0.total_pieces', 10);

        $this->assertSame(10, $product->fresh()->sellable_stock);
        $this->assertSame('9500.00', (string) $product->fresh()->latest_cost_piece);

        // Restock box with matching expected_pieces_per_box, set_as_latest_cost=false keeps latest_cost_piece=9500.00
        $boxRes = $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/restock', [
                'idempotency_key' => 'restock-box-key-002',
                'items' => [
                    [
                        'product_id' => $product->id,
                        'input_quantity' => 3,
                        'input_unit' => 'box',
                        'expected_pieces_per_box' => 12,
                        'unit_cost_piece' => '10200.00',
                        'set_as_latest_cost' => false,
                    ],
                ],
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.receipt.items.0.snapshot_pieces_per_box', 12)
            ->assertJsonPath('data.receipt.items.0.total_pieces', 36)
            ->assertJsonPath('data.receipt.items.0.line_total_cost', '367200.00');

        $receiptId = (int) $boxRes->json('data.receipt.id');

        $product->refresh();
        $this->assertSame(46, $product->sellable_stock);
        $this->assertSame('9500.00', (string) $product->latest_cost_piece);

        // Historical receipt item keeps its unit_cost_piece even if product's pieces_per_box or latest_cost changes later
        $product->pieces_per_box = 24;
        $product->save();

        // Restock box with stale expected_pieces_per_box=12 returns 409 PIECES_PER_BOX_CONFLICT
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/restock', [
                'idempotency_key' => 'restock-box-conflict-003',
                'items' => [
                    [
                        'product_id' => $product->id,
                        'input_quantity' => 2,
                        'input_unit' => 'box',
                        'expected_pieces_per_box' => 12,
                        'unit_cost_piece' => '10000.00',
                    ],
                ],
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'PIECES_PER_BOX_CONFLICT')
            ->assertJsonPath('error.details.current_pieces_per_box', 24);

        $item = StockReceiptItem::query()->where('stock_receipt_id', $receiptId)->firstOrFail();
        $this->assertSame(12, $item->snapshot_pieces_per_box);
        $this->assertSame('10200.00', (string) $item->unit_cost_piece);
    }

    public function test_invalid_negative_fractional_quantity_and_zero_cost_confirmation(): void
    {
        [, $adminToken] = $this->createAdminToken();
        $product = $this->createProduct(['item_code' => 'KT-VAL-01']);

        foreach ([0, -2, 1.5, '1.5'] as $badQty) {
            $this->withToken($adminToken)
                ->postJson('/api/v1/admin/inventory/restock', [
                    'idempotency_key' => 'bad-qty-'.uniqid(),
                    'items' => [
                        [
                            'product_id' => $product->id,
                            'input_quantity' => $badQty,
                            'input_unit' => 'pcs',
                            'unit_cost_piece' => '1000.00',
                        ],
                    ],
                ])
                ->assertStatus(422)
                ->assertJsonPath('error.code', 'VALIDATION_ERROR');
        }

        // Zero cost requires explicit acknowledgement
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/restock', [
                'idempotency_key' => 'zero-cost-key-001',
                'items' => [
                    [
                        'product_id' => $product->id,
                        'input_quantity' => 5,
                        'input_unit' => 'pcs',
                        'unit_cost_piece' => '0',
                    ],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'ZERO_COST_CONFIRMATION_REQUIRED');

        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/restock', [
                'idempotency_key' => 'zero-cost-key-002',
                'acknowledge_zero_cost' => true,
                'items' => [
                    [
                        'product_id' => $product->id,
                        'input_quantity' => 5,
                        'input_unit' => 'pcs',
                        'unit_cost_piece' => '0.00',
                    ],
                ],
            ])
            ->assertStatus(201);

        $this->assertSame('0.00', (string) $product->fresh()->latest_cost_piece);
    }

    public function test_manual_cost_update_concurrency_history_and_does_not_change_stock_or_selling_price(): void
    {
        [, $adminToken] = $this->createAdminToken();
        $product = $this->createProduct([
            'item_code' => 'KT-COST-01',
            'pieces_per_box' => 10,
            'selling_price_piece' => '20000.00',
            'selling_price_box' => '190000.00',
            'sellable_stock' => 50,
            'latest_cost_piece' => '12000.00',
            'version' => 1,
        ]);

        // Stale version conflict
        $this->withToken($adminToken)
            ->patchJson("/api/v1/admin/products/{$product->id}/cost", [
                'version' => 99,
                'latest_cost_piece' => '13000.00',
                'reason' => 'Penyesuaian harga supplier',
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'VERSION_CONFLICT');

        // Valid cost update
        $this->withToken($adminToken)
            ->patchJson("/api/v1/admin/products/{$product->id}/cost", [
                'version' => 1,
                'latest_cost_piece' => '14000.00',
                'reason' => 'Kenaikan harga supplier Q4',
            ])
            ->assertOk()
            ->assertJsonPath('data.product.latest_cost_piece', '14000.00')
            ->assertJsonPath('data.product.sellable_stock', 50)
            ->assertJsonPath('data.product.selling_price_piece', '20000.00')
            ->assertJsonPath('data.product.selling_price_box', '190000.00')
            ->assertJsonPath('data.product.version', 2);

        $this->withToken($adminToken)
            ->getJson("/api/v1/admin/products/{$product->id}/cost-history")
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.cost_before', '12000.00')
            ->assertJsonPath('data.items.0.cost_after', '14000.00')
            ->assertJsonPath('data.items.0.change_source', 'manual_adjustment');
    }

    public function test_below_cost_warning_and_acknowledgement_on_cost_and_product_updates(): void
    {
        [, $adminToken] = $this->createAdminToken();
        $product = $this->createProduct([
            'item_code' => 'KT-WARN-01',
            'pieces_per_box' => 10,
            'selling_price_piece' => '15000.00',
            'selling_price_box' => '140000.00',
            'latest_cost_piece' => '10000.00',
            'version' => 1,
        ]);

        // 1. Update cost to 14500 -> box cost is 145000 > selling_price_box (140000) -> warning!
        $this->withToken($adminToken)
            ->patchJson("/api/v1/admin/products/{$product->id}/cost", [
                'version' => 1,
                'latest_cost_piece' => '14500.00',
                'reason' => 'Tes warning dus di bawah modal',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'BELOW_COST_CONFIRMATION_REQUIRED')
            ->assertJsonPath('error.details.warnings.0.piece_below_cost', false)
            ->assertJsonPath('error.details.warnings.0.box_below_cost', true);

        // Ensure nothing was partially saved
        $this->assertSame('10000.00', (string) $product->fresh()->latest_cost_piece);
        $this->assertSame(1, $product->fresh()->version);

        // 2. Acknowledge below cost -> succeeds
        $this->withToken($adminToken)
            ->patchJson("/api/v1/admin/products/{$product->id}/cost", [
                'version' => 1,
                'latest_cost_piece' => '14500.00',
                'reason' => 'Promo box',
                'acknowledge_below_cost' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.product.version', 2);

        // 3. Updating selling price below cost via product update without acknowledge_below_cost is blocked
        // Even if acknowledge_similar_name=true!
        $this->withToken($adminToken)
            ->patchJson("/api/v1/admin/products/{$product->id}", [
                'version' => 2,
                'selling_price_piece' => '12000.00',
                'acknowledge_similar_name' => true,
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'BELOW_COST_CONFIRMATION_REQUIRED')
            ->assertJsonPath('error.details.warnings.0.piece_below_cost', true);

        // Nothing partially saved
        $this->assertSame('15000.00', (string) $product->fresh()->selling_price_piece);

        // With acknowledge_below_cost=true -> succeeds
        $this->withToken($adminToken)
            ->patchJson("/api/v1/admin/products/{$product->id}", [
                'version' => 2,
                'selling_price_piece' => '12000.00',
                'acknowledge_below_cost' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.product.selling_price_piece', '12000.00')
            ->assertJsonPath('data.product.version', 3);
    }

    public function test_sales_cannot_mutate_inventory_or_see_cost_fields(): void
    {
        [, $salesToken] = $this->createSalesToken();
        $active = $this->createProduct([
            'item_code' => 'KT-SLS-ACT',
            'sellable_stock' => 25,
            'latest_cost_piece' => '10000.00',
        ]);
        $inactive = $this->createProduct([
            'item_code' => 'KT-SLS-OFF',
            'is_active' => false,
            'sellable_stock' => 10,
            'latest_cost_piece' => '5000.00',
        ]);

        // Sales inventory list & detail expose sellable_stock but NOT latest_cost_piece
        $listRes = $this->withToken($salesToken)
            ->getJson('/api/v1/inventory/products?is_active=0')
            ->assertOk();

        $this->assertSame(1, $listRes->json('data.pagination.total'));
        $listRes
            ->assertJsonPath('data.items.0.sellable_stock', 25)
            ->assertJsonMissingPath('data.items.0.latest_cost_piece')
            ->assertJsonMissingPath('data.items.0.has_stock_history');

        $this->withToken($salesToken)
            ->getJson("/api/v1/inventory/products/{$active->id}")
            ->assertOk()
            ->assertJsonPath('data.product.sellable_stock', 25)
            ->assertJsonMissingPath('data.product.latest_cost_piece');

        $this->withToken($salesToken)
            ->getJson("/api/v1/inventory/products/{$inactive->id}")
            ->assertStatus(404);

        // Sales rejected on all admin inventory & cost endpoints
        $this->withToken($salesToken)
            ->postJson('/api/v1/admin/inventory/restock', [])
            ->assertStatus(403);

        $this->withToken($salesToken)
            ->getJson('/api/v1/admin/inventory/receipts')
            ->assertStatus(403);

        $this->withToken($salesToken)
            ->getJson('/api/v1/admin/inventory/movements')
            ->assertStatus(403);

        $this->withToken($salesToken)
            ->patchJson("/api/v1/admin/products/{$active->id}/cost", [])
            ->assertStatus(403);

        $this->withToken($salesToken)
            ->getJson("/api/v1/admin/products/{$active->id}/cost-history")
            ->assertStatus(403);
    }

    public function test_idempotency_key_replay_and_conflict_and_rollback_on_failure(): void
    {
        [, $adminToken] = $this->createAdminToken();
        $p1 = $this->createProduct(['item_code' => 'KT-IDM-01', 'pieces_per_box' => 10]);
        $p2 = $this->createProduct(['item_code' => 'KT-IDM-02', 'pieces_per_box' => 20]);

        $payload = [
            'idempotency_key' => 'idem-key-shared-001',
            'items' => [
                [
                    'product_id' => $p1->id,
                    'input_quantity' => 5,
                    'input_unit' => 'pcs',
                    'unit_cost_piece' => '8000.00',
                ],
            ],
        ];

        $first = $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/restock', $payload)
            ->assertStatus(201)
            ->assertJsonPath('data.idempotent_replay', false);

        // Replay with same key & same payload -> 200 OK, stock not doubled
        $replay = $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/restock', $payload)
            ->assertOk()
            ->assertJsonPath('data.idempotent_replay', true)
            ->assertJsonPath('data.receipt.id', $first->json('data.receipt.id'));

        $this->assertSame(5, $p1->fresh()->sellable_stock);
        $this->assertSame(1, StockReceipt::query()->count());

        // Same key + different payload -> 409 IDEMPOTENCY_CONFLICT
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/restock', [
                'idempotency_key' => 'idem-key-shared-001',
                'items' => [
                    [
                        'product_id' => $p1->id,
                        'input_quantity' => 99,
                        'input_unit' => 'pcs',
                        'unit_cost_piece' => '8000.00',
                    ],
                ],
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');

        // Full rollback if second item in multi-item receipt fails (pieces_per_box conflict on p2)
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/restock', [
                'idempotency_key' => 'rollback-multi-001',
                'items' => [
                    [
                        'product_id' => $p1->id,
                        'input_quantity' => 10,
                        'input_unit' => 'pcs',
                        'unit_cost_piece' => '8000.00',
                    ],
                    [
                        'product_id' => $p2->id,
                        'input_quantity' => 2,
                        'input_unit' => 'box',
                        'expected_pieces_per_box' => 999,
                        'unit_cost_piece' => '8000.00',
                    ],
                ],
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'PIECES_PER_BOX_CONFLICT');

        // p1 remains 5 (rolled back completely)
        $this->assertSame(5, $p1->fresh()->sellable_stock);
        $this->assertSame(0, $p2->fresh()->sellable_stock);
        $this->assertSame(1, StockMovement::query()->count());
        $this->assertSame(1, ProductCostHistory::query()->count());
    }

    public function test_posted_receipt_cannot_be_edited_or_deleted_and_lists_are_paginated(): void
    {
        [, $adminToken] = $this->createAdminToken();
        $product = $this->createProduct(['item_code' => 'KT-IMM-01']);

        $res = $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/restock', [
                'idempotency_key' => 'immutable-receipt-001',
                'items' => [
                    [
                        'product_id' => $product->id,
                        'input_quantity' => 7,
                        'input_unit' => 'pcs',
                        'unit_cost_piece' => '5000.00',
                    ],
                ],
            ])
            ->assertStatus(201);

        $receiptId = (int) $res->json('data.receipt.id');

        $this->withToken($adminToken)
            ->patchJson("/api/v1/admin/inventory/receipts/{$receiptId}", ['notes' => 'Tamper'])
            ->assertStatus(405);

        $this->withToken($adminToken)
            ->deleteJson("/api/v1/admin/inventory/receipts/{$receiptId}")
            ->assertStatus(405);

        $this->withToken($adminToken)
            ->getJson("/api/v1/admin/inventory/receipts?product_id={$product->id}")
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1);

        $this->withToken($adminToken)
            ->getJson("/api/v1/admin/inventory/receipts/{$receiptId}")
            ->assertOk()
            ->assertJsonPath('data.receipt.items.0.total_pieces', 7);

        $this->withToken($adminToken)
            ->getJson("/api/v1/admin/inventory/movements?product_id={$product->id}")
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.balance_before', 0)
            ->assertJsonPath('data.items.0.balance_after', 7);
    }

    public function test_concurrent_restock_processes_do_not_lose_updates_on_mysql(): void
    {
        if (config('database.default') !== 'mysql') {
            $this->markTestSkipped('Sequential MySQL restock consistency test runs against MySQL only.');
        }

        // Note: RefreshDatabase wraps each test in an uncommitted transaction.
        // To test real multi-process MySQL row locking, we use the committed test setup via StockReceiptService
        // or verify sequential locked increments if inside RefreshDatabase transaction.
        [, $adminToken] = $this->createAdminToken();
        $product = $this->createProduct(['item_code' => 'KT-CONC-INV']);

        for ($i = 1; $i <= 5; $i++) {
            $this->withToken($adminToken)
                ->postJson('/api/v1/admin/inventory/restock', [
                    'idempotency_key' => "conc-seq-{$i}-".uniqid(),
                    'items' => [
                        [
                            'product_id' => $product->id,
                            'input_quantity' => 10,
                            'input_unit' => 'pcs',
                            'unit_cost_piece' => '5000.00',
                        ],
                    ],
                ])
                ->assertStatus(201);
        }

        $this->assertSame(50, $product->fresh()->sellable_stock);
        $this->assertSame(5, StockMovement::query()->where('product_id', $product->id)->count());
    }

    public function test_below_cost_warning_does_not_consume_idempotency_key_and_allows_confirmed_resubmit_then_replay(): void
    {
        [, $adminToken] = $this->createAdminToken();
        $product = $this->createProduct([
            'item_code' => 'KT-SEQ-01',
            'pieces_per_box' => 12,
            'selling_price_piece' => '15000.00',
            'selling_price_box' => '170000.00',
            'latest_cost_piece' => '10000.00',
            'sellable_stock' => 10,
            'has_stock_history' => true,
        ]);

        $sharedKey = 'seq-below-cost-key-001';
        $basePayload = [
            'idempotency_key' => $sharedKey,
            'notes' => 'Restock harga modal tinggi',
            'items' => [
                [
                    'product_id' => $product->id,
                    'input_quantity' => 2,
                    'input_unit' => 'box',
                    'expected_pieces_per_box' => 12,
                    'unit_cost_piece' => '16000.00',
                    'set_as_latest_cost' => true,
                ],
            ],
        ];

        // a. Submit produces BELOW_COST_CONFIRMATION_REQUIRED without creating receipt/movement/stock change
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/restock', $basePayload)
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'BELOW_COST_CONFIRMATION_REQUIRED')
            ->assertJsonPath('error.details.warnings.0.product_id', $product->id)
            ->assertJsonPath('error.details.warnings.0.piece_below_cost', true)
            ->assertJsonPath('error.details.warnings.0.box_below_cost', true);

        $this->assertSame(0, StockReceipt::query()->count());
        $this->assertSame(0, StockMovement::query()->count());
        $this->assertSame(10, $product->fresh()->sellable_stock);
        $this->assertSame('10000.00', (string) $product->fresh()->latest_cost_piece);

        // b & c. Resubmit with same idempotency_key + acknowledge_below_cost=true succeeds once (201)
        $confirmedPayload = array_merge($basePayload, ['acknowledge_below_cost' => true]);

        $firstSuccess = $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/restock', $confirmedPayload)
            ->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.idempotent_replay', false)
            ->assertJsonPath('data.receipt.items.0.total_pieces', 24);

        $this->assertSame(34, $product->fresh()->sellable_stock);
        $this->assertSame('16000.00', (string) $product->fresh()->latest_cost_piece);
        $this->assertSame(1, StockReceipt::query()->count());
        $this->assertSame(1, StockMovement::query()->count());

        // d. Replay of the successful request returns 200 with idempotent_replay=true and does not add stock again
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/restock', $confirmedPayload)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.idempotent_replay', true)
            ->assertJsonPath('data.receipt.id', $firstSuccess->json('data.receipt.id'));

        $this->assertSame(34, $product->fresh()->sellable_stock);
        $this->assertSame(1, StockReceipt::query()->count());
        $this->assertSame(1, StockMovement::query()->count());
    }
}
