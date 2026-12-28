<?php

namespace Tests\Feature\Api\V1;

use App\Models\AuditLog;
use App\Models\Product;
use App\Models\ProductCostHistory;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\ProductDeleteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProductDeleteTest extends TestCase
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

    public function test_hard_delete_unused_product_removes_row_allows_code_reuse_with_new_id_and_preserves_audit(): void
    {
        [$admin, $adminToken] = $this->createAdminToken();
        [, $salesToken] = $this->createSalesToken();

        // Create product with cost history only (Case B)
        $createRes = $this->withToken($adminToken)
            ->postJson('/api/v1/admin/products/unified', [
                'idempotency_key' => 'hard-del-create-001',
                'item_code' => 'BNK-02',
                'name' => 'Boneka 2',
                'pieces_per_box' => 6,
                'selling_price_piece' => '10000.00',
                'selling_price_box' => '55000.00',
                'latest_cost_piece' => '7000.00',
            ])
            ->assertStatus(201);

        $oldId = (int) $createRes->json('data.product.id');

        // Sales rejected
        $this->app['auth']->forgetGuards();
        $this->withToken($salesToken)
            ->deleteJson("/api/v1/admin/products/{$oldId}", ['version' => 1])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN');

        // Admin hard-deletes product
        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)
            ->deleteJson("/api/v1/admin/products/{$oldId}", ['version' => 1])
            ->assertOk()
            ->assertJsonPath('data.deleted', true)
            ->assertJsonPath('data.id', $oldId)
            ->assertJsonPath('data.item_code', 'BNK-02');

        // 2. Completely gone from products table, even with withTrashed()
        $this->assertNull(Product::withTrashed()->find($oldId));
        $this->assertDatabaseMissing('products', ['id' => $oldId]);

        // 3. Supporting cost history cleaned up
        $this->assertSame(0, ProductCostHistory::query()->where('product_id', $oldId)->count());

        // 5. Independent audit log preserved for oldId
        $deleteAudit = AuditLog::query()
            ->where('target_type', 'product')
            ->where('entity_id', $oldId)
            ->where('action', 'product.deleted')
            ->first();
        $this->assertNotNull($deleteAudit);
        $this->assertSame($admin->id, $deleteAudit->actor_id);
        $this->assertSame('BNK-02', $deleteAudit->changes['before']['item_code']);
        $this->assertTrue($deleteAudit->changes['hard_deleted']);

        // 12. Replaying old create idempotency_key returns 410 IDEMPOTENCY_RESOURCE_DELETED (does not recreate product)
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/products/unified', [
                'idempotency_key' => 'hard-del-create-001',
                'item_code' => 'BNK-02',
                'name' => 'Boneka 2',
                'pieces_per_box' => 6,
                'selling_price_piece' => '10000.00',
                'selling_price_box' => '55000.00',
                'latest_cost_piece' => '7000.00',
            ])
            ->assertStatus(410)
            ->assertJsonPath('error.code', 'IDEMPOTENCY_RESOURCE_DELETED');

        // Old ID requests return 404
        $this->withToken($adminToken)->getJson("/api/v1/products/{$oldId}")->assertStatus(404);
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/restock', [
                'idempotency_key' => 'restock-deleted-id-001',
                'items' => [
                    [
                        'product_id' => $oldId,
                        'input_quantity' => 5,
                        'input_unit' => 'pcs',
                        'unit_cost_piece' => '7000.00',
                    ],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');

        // 4. Same item_code can be reused with a NEW idempotency_key and gets a NEW ID
        $recreated = $this->withToken($adminToken)
            ->postJson('/api/v1/admin/products/unified', [
                'idempotency_key' => 'hard-del-recreate-002',
                'item_code' => 'BNK-02',
                'name' => 'Boneka 2 Edisi Baru',
                'pieces_per_box' => 6,
                'selling_price_piece' => '10000.00',
                'selling_price_box' => '55000.00',
                'latest_cost_piece' => '7000.00',
            ])
            ->assertStatus(201);

        $newId = (int) $recreated->json('data.product.id');
        $this->assertNotSame($oldId, $newId);
        $this->assertGreaterThan($oldId, $newId);

        // Old audit remains tied to oldId, not newId
        $this->assertSame(0, AuditLog::query()->where('target_type', 'product')->where('entity_id', $newId)->where('action', 'product.deleted')->count());
        $this->assertSame(1, AuditLog::query()->where('target_type', 'product')->where('entity_id', $oldId)->where('action', 'product.deleted')->count());
    }

    public function test_hard_delete_allowed_with_stock_and_history_snapshot_preserved(): void
    {
        [$admin, $adminToken] = $this->createAdminToken();

        $withStock = new Product();
        $withStock->forceFill([
            'item_code' => 'KT-HD-STK',
            'name' => 'Berstok',
            'normalized_name' => 'berstok',
            'pieces_per_box' => 10,
            'selling_price_piece' => '10000.00',
            'selling_price_box' => '95000.00',
            'sellable_stock' => 5,
            'has_stock_history' => true,
            'is_active' => true,
            'version' => 1,
        ]);
        $withStock->save();

        // Stok tersisa tidak lagi menghalangi hard delete permanen.
        $this->withToken($adminToken)
            ->deleteJson("/api/v1/admin/products/{$withStock->id}", ['version' => 1])
            ->assertOk()
            ->assertJsonPath('data.deleted', true);
        $this->assertNull(Product::withTrashed()->find($withStock->id));

        $zeroWithHistory = new Product();
        $zeroWithHistory->forceFill([
            'item_code' => 'KT-HD-HIST',
            'name' => 'Nol Dengan Histori',
            'normalized_name' => 'nol dengan histori',
            'pieces_per_box' => 10,
            'selling_price_piece' => '10000.00',
            'selling_price_box' => '95000.00',
            'sellable_stock' => 0,
            'has_stock_history' => true,
            'is_active' => true,
            'version' => 1,
        ]);
        $zeroWithHistory->save();

        StockMovement::query()->create([
            'product_id' => $zeroWithHistory->id,
            'movement_type' => 'restock',
            'quantity_delta' => 10,
            'balance_before' => 0,
            'balance_after' => 10,
            'reference_type' => 'stock_receipt',
            'reference_id' => 1,
            'actor_id' => $admin->id,
        ]);

        $this->withToken($adminToken)
            ->deleteJson("/api/v1/admin/products/{$zeroWithHistory->id}", ['version' => 1])
            ->assertOk()
            ->assertJsonPath('data.deleted', true);

        $this->assertNull(Product::withTrashed()->find($zeroWithHistory->id));
        // Riwayat mutasi tetap ada sebagai snapshot tanpa product_id.
        $movement = StockMovement::query()->where('item_code_snapshot', 'KT-HD-HIST')->first();
        $this->assertNotNull($movement);
        $this->assertNull($movement->product_id);
    }

    public function test_version_conflict_race_restock_and_rollback_on_cleanup_failure(): void
    {
        [$admin, $adminToken] = $this->createAdminToken();

        $product = Product::query()->create([
            'item_code' => 'KT-HD-RACE',
            'name' => 'Produk Konkuren',
            'normalized_name' => 'produk konkuren',
            'pieces_per_box' => 6,
            'selling_price_piece' => '10000.00',
            'selling_price_box' => '55000.00',
            'is_active' => true,
            'version' => 1,
        ]);

        // Version conflict
        $this->withToken($adminToken)
            ->deleteJson("/api/v1/admin/products/{$product->id}", ['version' => 99])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'VERSION_CONFLICT');

        // Rollback test if cleanup fails mid-transaction
        ProductCostHistory::query()->create([
            'product_id' => $product->id,
            'cost_before' => null,
            'cost_after' => '7000.00',
            'change_source' => 'manual_adjustment',
            'reason' => 'Test rollback',
            'actor_id' => $admin->id,
        ]);

        DB::listen(function ($query): void {
            if (str_contains($query->sql, 'delete from `products`') || str_contains($query->sql, 'delete from "products"')) {
                throw new \RuntimeException('Simulated DB delete failure on products');
            }
        });

        try {
            app(ProductDeleteService::class)->hardDelete($product->id, 1, $admin);
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Simulated DB delete failure on products', $e->getMessage());
        }

        // Cleanup of ProductCostHistory was rolled back along with product delete
        $this->assertNotNull(Product::query()->find($product->id));
        $this->assertSame(1, ProductCostHistory::query()->where('product_id', $product->id)->count());
    }

    public function test_race_restock_vs_hard_delete_consistency(): void
    {
        [, $adminToken] = $this->createAdminToken();

        $product = Product::query()->create([
            'item_code' => 'KT-HD-RST',
            'name' => 'Produk Race Restock',
            'normalized_name' => 'produk race restock',
            'pieces_per_box' => 6,
            'selling_price_piece' => '10000.00',
            'selling_price_box' => '55000.00',
            'is_active' => true,
            'version' => 1,
        ]);

        // Restock occurs first -> hard delete tetap boleh (riwayat snapshot)
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/inventory/restock', [
                'idempotency_key' => 'hd-race-restock-001',
                'items' => [
                    [
                        'product_id' => $product->id,
                        'input_quantity' => 6,
                        'input_unit' => 'pcs',
                        'unit_cost_piece' => '7000.00',
                    ],
                ],
            ])
            ->assertStatus(201);

        $this->withToken($adminToken)
            ->deleteJson("/api/v1/admin/products/{$product->id}", ['version' => 1])
            ->assertOk()
            ->assertJsonPath('data.deleted', true);

        $this->assertNull(Product::withTrashed()->find($product->id));
    }

    public function test_purge_soft_deleted_products_dry_run_and_selective_execute(): void
    {
        [$admin] = $this->createAdminToken();

        $eligibleTrashed = Product::query()->create([
            'item_code' => 'KT-TRASH-OK',
            'name' => 'Trashed Eligible',
            'normalized_name' => 'trashed eligible',
            'pieces_per_box' => 6,
            'selling_price_piece' => '10000.00',
            'selling_price_box' => '55000.00',
            'is_active' => true,
            'version' => 1,
        ]);
        $eligibleTrashed->delete();

        $blockedTrashed = new Product();
        $blockedTrashed->forceFill([
            'item_code' => 'KT-TRASH-BLK',
            'name' => 'Trashed Blocked',
            'normalized_name' => 'trashed blocked',
            'pieces_per_box' => 6,
            'selling_price_piece' => '10000.00',
            'selling_price_box' => '55000.00',
            'sellable_stock' => 2,
            'has_stock_history' => true,
            'is_active' => true,
            'version' => 1,
        ]);
        $blockedTrashed->save();
        $blockedTrashed->delete();

        // 13. Dry run does not delete any record
        $this->artisan('app:purge-soft-deleted-products')
            ->expectsOutputToContain('Mode DRY RUN: tidak ada data yang diubah.')
            ->assertSuccessful();

        $this->assertNotNull(Product::withTrashed()->find($eligibleTrashed->id));
        $this->assertNotNull(Product::withTrashed()->find($blockedTrashed->id));

        // 14. Execute purges both: stok tersisa tidak lagi menghalangi hard delete
        $this->artisan('app:purge-soft-deleted-products', [
            '--id' => [$eligibleTrashed->id, $blockedTrashed->id],
            '--execute' => true,
            '--force' => true,
        ])
            ->expectsOutputToContain('Selesai: 2 produk dihapus permanen, 0 dilewati.')
            ->assertSuccessful();

        $this->assertNull(Product::withTrashed()->find($eligibleTrashed->id));
        $this->assertNull(Product::withTrashed()->find($blockedTrashed->id));

        $purgeAudit = AuditLog::query()
            ->where('target_type', 'product')
            ->where('entity_id', $eligibleTrashed->id)
            ->where('action', 'product.purged_soft_deleted')
            ->first();
        $this->assertNotNull($purgeAudit);
    }
}
