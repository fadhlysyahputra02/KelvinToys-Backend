<?php

namespace Tests\Feature\Api\V1;

use App\Models\AuditLog;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\StockOperation;
use App\Models\User;
use App\Services\StockOperationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StockOperationTest extends TestCase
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
            'item_code' => 'KT-4B-'.strtoupper(substr(uniqid(), -5)),
            'name' => 'Mainan Kondisi',
            'normalized_name' => 'mainan kondisi',
            'pieces_per_box' => 12,
            'selling_price_piece' => '15000.00',
            'selling_price_box' => '170000.00',
            'sellable_stock' => 0,
            'unsellable_stock' => 0,
            'latest_cost_piece' => null,
            'has_stock_history' => false,
            'is_active' => true,
            'version' => 1,
        ], $overrides));
        $product->save();

        return $product->refresh();
    }

    public function test_mark_unsellable_receive_restore_and_write_off_without_changing_cost_or_selling_price(): void
    {
        [, $adminToken] = $this->createAdminToken();
        $product = $this->createProduct([
            'item_code' => 'KT-COND-01',
            'sellable_stock' => 30,
            'unsellable_stock' => 0,
            'latest_cost_piece' => null,
            'has_stock_history' => true,
        ]);

        // A. MARK_UNSELLABLE (1 box = 12 pcs) -> sellable 18, unsellable 12, total physical 30
        $markRes = $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/operations/mark-unsellable', [
                'idempotency_key' => 'op-mark-001',
                'product_id' => $product->id,
                'input_quantity' => 1,
                'input_unit' => 'box',
                'expected_pieces_per_box' => 12,
                'reason' => 'Dus penyok di gudang',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.idempotent_replay', false)
            ->assertJsonPath('data.product.sellable_stock', 18)
            ->assertJsonPath('data.product.unsellable_stock', 12)
            ->assertJsonPath('data.product.latest_cost_piece', null);

        $movements = $markRes->json('data.operation.movements');
        $this->assertCount(2, $movements);
        $this->assertNotNull($movements[0]['pair_group_id']);
        $this->assertSame($movements[0]['pair_group_id'], $movements[1]['pair_group_id']);

        // A rejected if sellable insufficient
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/operations/mark-unsellable', [
                'idempotency_key' => 'op-mark-insuff-001',
                'product_id' => $product->id,
                'input_quantity' => 19,
                'input_unit' => 'pcs',
                'reason' => 'Melebihi saldo',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INSUFFICIENT_STOCK');

        // B. RECEIVE_UNSELLABLE (5 pcs) -> sellable 18, unsellable 17, latest_cost_piece still null
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/operations/receive-unsellable', [
                'idempotency_key' => 'op-recv-unsell-001',
                'product_id' => $product->id,
                'input_quantity' => 5,
                'input_unit' => 'pcs',
                'reason' => 'Datang pecah dari ekspedisi',
                'external_reference' => 'SJ-EXP-991',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.product.sellable_stock', 18)
            ->assertJsonPath('data.product.unsellable_stock', 17)
            ->assertJsonPath('data.product.latest_cost_piece', null)
            ->assertJsonPath('data.operation.external_reference', 'SJ-EXP-991');

        // C. RESTORE_SELLABLE (7 pcs) -> sellable 25, unsellable 10, total physical 35, latest_cost_piece still null
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/operations/restore-sellable', [
                'idempotency_key' => 'op-restore-001',
                'product_id' => $product->id,
                'input_quantity' => 7,
                'input_unit' => 'pcs',
                'reason' => 'Hanya plastik luar robek, barang utuh',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.product.sellable_stock', 25)
            ->assertJsonPath('data.product.unsellable_stock', 10)
            ->assertJsonPath('data.product.latest_cost_piece', null);

        // D. WRITE_OFF_UNSELLABLE (4 pcs) -> sellable 25, unsellable 6
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/operations/write-off-unsellable', [
                'idempotency_key' => 'op-writeoff-001',
                'product_id' => $product->id,
                'input_quantity' => 4,
                'input_unit' => 'pcs',
                'reason' => 'Mainan pecah tidak bisa diperbaiki',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.product.sellable_stock', 25)
            ->assertJsonPath('data.product.unsellable_stock', 6)
            ->assertJsonPath('data.product.selling_price_piece', '15000.00')
            ->assertJsonPath('data.product.selling_price_box', '170000.00');
    }

    public function test_stock_adjustment_up_down_zero_no_op_negative_rejected_and_snapshot_conflict(): void
    {
        [, $adminToken] = $this->createAdminToken();
        $product = $this->createProduct([
            'item_code' => 'KT-ADJ-01',
            'sellable_stock' => 20,
            'unsellable_stock' => 5,
            'version' => 1,
        ]);

        // Negative physical count rejected
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/operations/adjust', [
                'idempotency_key' => 'adj-neg-001',
                'product_id' => $product->id,
                'stock_bucket' => 'sellable',
                'counted_physical_qty' => -1,
                'expected_version' => 1,
                'expected_system_balance' => 20,
                'reason' => 'Negatif tidak sah',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');

        // Zero delta adjustment (no_op=true) does NOT create StockMovement
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/operations/adjust', [
                'idempotency_key' => 'adj-noop-001',
                'product_id' => $product->id,
                'stock_bucket' => 'sellable',
                'counted_physical_qty' => 20,
                'expected_version' => 1,
                'expected_system_balance' => 20,
                'reason' => 'Stock opname sesuai',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.operation.no_op', true)
            ->assertJsonPath('data.operation.delta_pieces', 0);

        $this->assertSame(0, StockMovement::query()->where('product_id', $product->id)->count());

        // Adjustment up on sellable (20 -> 23)
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/operations/adjust', [
                'idempotency_key' => 'adj-up-001',
                'product_id' => $product->id,
                'stock_bucket' => 'sellable',
                'counted_physical_qty' => 23,
                'expected_version' => 1,
                'expected_system_balance' => 20,
                'reason' => 'Selisih hitung fisik lebih 3 pcs',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.operation.delta_pieces', 3)
            ->assertJsonPath('data.product.sellable_stock', 23)
            ->assertJsonPath('data.product.version', 2);

        // Stale snapshot (version=1 or system_balance=20) rejected with 409 STOCK_SNAPSHOT_CONFLICT
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/operations/adjust', [
                'idempotency_key' => 'adj-stale-001',
                'product_id' => $product->id,
                'stock_bucket' => 'sellable',
                'counted_physical_qty' => 19,
                'expected_version' => 1,
                'expected_system_balance' => 20,
                'reason' => 'Hitungan lama',
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'STOCK_SNAPSHOT_CONFLICT')
            ->assertJsonPath('error.details.current_version', 2)
            ->assertJsonPath('error.details.current_bucket_balance', 23);

        // Adjustment down on unsellable (5 -> 2)
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/operations/adjust', [
                'idempotency_key' => 'adj-down-unsell-001',
                'product_id' => $product->id,
                'stock_bucket' => 'unsellable',
                'counted_physical_qty' => 2,
                'expected_version' => 2,
                'expected_system_balance' => 5,
                'reason' => 'Selisih hitung fisik rusak kurang 3 pcs',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.operation.delta_pieces', -3)
            ->assertJsonPath('data.product.unsellable_stock', 2)
            ->assertJsonPath('data.product.version', 3);
    }

    public function test_idempotency_replay_even_after_version_change_and_pieces_per_box_conflict(): void
    {
        [, $adminToken] = $this->createAdminToken();
        $product = $this->createProduct([
            'item_code' => 'KT-4B-IDEM',
            'pieces_per_box' => 12,
            'sellable_stock' => 24,
            'version' => 1,
        ]);

        $payload = [
            'idempotency_key' => 'idem-4b-adj-001',
            'product_id' => $product->id,
            'stock_bucket' => 'sellable',
            'counted_physical_qty' => 22,
            'expected_version' => 1,
            'expected_system_balance' => 24,
            'reason' => 'Koreksi fisik awal',
        ];

        $first = $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/operations/adjust', $payload)
            ->assertStatus(201)
            ->assertJsonPath('data.idempotent_replay', false)
            ->assertJsonPath('data.product.version', 2);

        // Replay of the exact same successful request returns 200 (not 409 conflict!)
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/operations/adjust', $payload)
            ->assertOk()
            ->assertJsonPath('data.idempotent_replay', true)
            ->assertJsonPath('data.operation.id', $first->json('data.operation.id'));

        $this->assertSame(22, $product->fresh()->sellable_stock);

        // Same key with different payload -> 409 IDEMPOTENCY_CONFLICT
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/operations/adjust', array_merge($payload, [
                'counted_physical_qty' => 21,
            ]))
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');

        // Box conversion conflict
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/operations/mark-unsellable', [
                'idempotency_key' => 'idem-4b-box-conflict',
                'product_id' => $product->id,
                'input_quantity' => 1,
                'input_unit' => 'box',
                'expected_pieces_per_box' => 6,
                'reason' => 'Isi dus basi',
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'PIECES_PER_BOX_CONFLICT');
    }

    public function test_rollback_if_movement_write_fails_and_inactive_product_rejected(): void
    {
        [$admin, $adminToken] = $this->createAdminToken();
        $active = $this->createProduct(['item_code' => 'KT-4B-RB', 'sellable_stock' => 20]);
        $inactive = $this->createProduct(['item_code' => 'KT-4B-OFF', 'is_active' => false, 'sellable_stock' => 10]);

        // Inactive product rejected
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/operations/mark-unsellable', [
                'idempotency_key' => 'op-inactive-001',
                'product_id' => $inactive->id,
                'input_quantity' => 2,
                'input_unit' => 'pcs',
                'reason' => 'Nonaktif',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'PRODUCT_INACTIVE');

        // Rollback if StockMovement insert fails mid-transaction
        DB::listen(function ($query): void {
            if (str_contains($query->sql, 'insert into `stock_movements`') || str_contains($query->sql, 'insert into "stock_movements"')) {
                throw new \RuntimeException('Simulated DB failure on stock_movements');
            }
        });

        try {
            app(StockOperationService::class)->executeConditionOperation(
                operationType: StockOperation::TYPE_MARK_UNSELLABLE,
                idempotencyKey: 'op-rb-001',
                data: [
                    'product_id' => $active->id,
                    'input_quantity' => 5,
                    'input_unit' => 'pcs',
                    'reason' => 'Rollback test',
                ],
                actor: $admin,
            );
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Simulated DB failure on stock_movements', $e->getMessage());
        }

        $active->refresh();
        $this->assertSame(20, $active->sellable_stock);
        $this->assertSame(0, $active->unsellable_stock);
        $this->assertSame(0, StockOperation::query()->count());
        $this->assertSame(0, StockMovement::query()->count());
        $this->assertSame(0, AuditLog::query()->where('target_type', 'stock_operation')->count());
    }

    public function test_sales_rejected_and_does_not_see_unsellable_stock_and_hard_delete_allowed_after_4b_history(): void
    {
        [, $adminToken] = $this->createAdminToken();
        [, $salesToken] = $this->createSalesToken();

        $product = $this->createProduct([
            'item_code' => 'KT-4B-DEL',
            'sellable_stock' => 0,
            'unsellable_stock' => 0,
            'has_stock_history' => false,
        ]);

        // Sales rejected on all operation endpoints
        $this->withToken($salesToken)->getJson('/api/v1/admin/inventory/operations')->assertStatus(403);
        $this->withToken($salesToken)->postJson('/api/v1/admin/inventory/operations/receive-unsellable', [])->assertStatus(403);

        // Sales inventory response MUST NOT contain unsellable_stock or latest_cost_piece
        $this->withToken($salesToken)
            ->getJson("/api/v1/inventory/products/{$product->id}")
            ->assertOk()
            ->assertJsonMissingPath('data.product.unsellable_stock')
            ->assertJsonMissingPath('data.product.latest_cost_piece')
            ->assertJsonMissingPath('data.product.can_delete');

        // Receive 5 unsellable, then write off 5 unsellable -> both balances 0, but has 4B history!
        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/operations/receive-unsellable', [
                'idempotency_key' => 'op-del-recv-001',
                'product_id' => $product->id,
                'input_quantity' => 5,
                'input_unit' => 'pcs',
                'reason' => 'Rusak datang',
            ])
            ->assertStatus(201);

        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/operations/write-off-unsellable', [
                'idempotency_key' => 'op-del-wo-001',
                'product_id' => $product->id,
                'input_quantity' => 5,
                'input_unit' => 'pcs',
                'reason' => 'Dibuang',
            ])
            ->assertStatus(201);

        $product->refresh();
        $this->assertSame(0, $product->sellable_stock);
        $this->assertSame(0, $product->unsellable_stock);

        // Operations list & movements filterable by stock_bucket
        $this->withToken($adminToken)
            ->getJson("/api/v1/admin/inventory/operations?product_id={$product->id}&stock_bucket=unsellable")
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 2);

        $this->withToken($adminToken)
            ->getJson("/api/v1/admin/inventory/movements?product_id={$product->id}&stock_bucket=unsellable")
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 2);

        // Syarat baru gudang luar (28 Des): barang benar-benar terhapus
        // permanen meski punya riwayat operasi/mutasi, dan riwayatnya
        // tetap tampil sebagai snapshot. Penolakan 422 hanya untuk
        // pesanan aktif draft/confirmed atau retur menunggu inspeksi
        // (dicakup ExternalWarehouseTest/ProductDeleteTest).
        $this->withToken($adminToken)
            ->deleteJson("/api/v1/admin/products/{$product->id}", ['version' => $product->version])
            ->assertOk()
            ->assertJsonPath('data.deleted', true);

        $this->assertNull(Product::withTrashed()->find($product->id));
        $this->assertSame(2, StockOperation::query()->where('item_code_snapshot', 'KT-4B-DEL')->whereNull('product_id')->count());
        $this->assertSame(2, StockMovement::query()->where('item_code_snapshot', 'KT-4B-DEL')->whereNull('product_id')->count());

        // Riwayat tetap tampil di daftar operasi & mutasi setelah hapus.
        $this->withToken($adminToken)
            ->getJson('/api/v1/admin/inventory/operations?stock_bucket=unsellable')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 2);

        $this->withToken($adminToken)
            ->getJson('/api/v1/admin/inventory/movements?stock_bucket=unsellable')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 2);
    }

    public function test_sequential_restock_transfer_and_adjustment_consistency_on_mysql(): void
    {
        if (config('database.default') !== 'mysql') {
            $this->markTestSkipped('MySQL consistency test runs against MySQL only.');
        }

        [, $adminToken] = $this->createAdminToken();
        $product = $this->createProduct(['item_code' => 'KT-4B-SEQ', 'sellable_stock' => 0, 'unsellable_stock' => 0]);

        // 1. Restock +20 sellable
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/restock', [
                'idempotency_key' => 'seq-4b-restock-001',
                'items' => [
                    [
                        'product_id' => $product->id,
                        'input_quantity' => 20,
                        'input_unit' => 'pcs',
                        'unit_cost_piece' => '5000.00',
                    ],
                ],
            ])
            ->assertStatus(201);

        // 2. Mark 6 unsellable -> sellable 14, unsellable 6
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/operations/mark-unsellable', [
                'idempotency_key' => 'seq-4b-mark-001',
                'product_id' => $product->id,
                'input_quantity' => 6,
                'input_unit' => 'pcs',
                'reason' => 'Rusak sebagian',
            ])
            ->assertStatus(201);

        // 3. Adjust sellable 14 -> 15
        $product->refresh();
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/operations/adjust', [
                'idempotency_key' => 'seq-4b-adj-001',
                'product_id' => $product->id,
                'stock_bucket' => 'sellable',
                'counted_physical_qty' => 15,
                'expected_version' => $product->version,
                'expected_system_balance' => 14,
                'reason' => 'Opname',
            ])
            ->assertStatus(201);

        $product->refresh();
        $this->assertSame(15, $product->sellable_stock);
        $this->assertSame(6, $product->unsellable_stock);
    }
}
