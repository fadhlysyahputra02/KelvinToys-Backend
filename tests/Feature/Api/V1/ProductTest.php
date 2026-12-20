<?php

namespace Tests\Feature\Api\V1;

use App\Models\AuditLog;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ProductTest extends TestCase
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

    public function test_administrator_can_create_update_and_toggle_product_status(): void
    {
        [$admin, $adminToken] = $this->createAdminToken();

        $createRes = $this->withToken($adminToken)
            ->postJson('/api/v1/admin/products', [
                'item_code' => '  kt-001 ',
                'name' => 'Mobil Remote Control',
                'pieces_per_box' => 12,
                'selling_price_piece' => '45000.50',
                'selling_price_box' => '510000',
            ]);

        $createRes
            ->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.product.item_code', 'KT-001')
            ->assertJsonPath('data.product.name', 'Mobil Remote Control')
            ->assertJsonPath('data.product.pieces_per_box', 12)
            ->assertJsonPath('data.product.selling_price_piece', '45000.50')
            ->assertJsonPath('data.product.selling_price_box', '510000.00')
            ->assertJsonPath('data.product.is_active', true)
            ->assertJsonPath('data.product.version', 1)
            ->assertJsonMissingPath('data.product.normalized_name')
            ->assertJsonMissingPath('data.product.stock')
            ->assertJsonMissingPath('data.product.cost');

        $productId = (int) $createRes->json('data.product.id');

        $updateRes = $this->withToken($adminToken)
            ->patchJson("/api/v1/admin/products/{$productId}", [
                'version' => 1,
                'name' => 'Mobil Remote Control Turbo',
                'selling_price_piece' => '47500.25',
                'acknowledge_similar_name' => true,
            ]);

        $updateRes
            ->assertOk()
            ->assertJsonPath('data.product.name', 'Mobil Remote Control Turbo')
            ->assertJsonPath('data.product.selling_price_piece', '47500.25')
            ->assertJsonPath('data.product.version', 2);

        $statusRes = $this->withToken($adminToken)
            ->patchJson("/api/v1/admin/products/{$productId}/status", [
                'version' => 2,
                'is_active' => false,
            ]);

        $statusRes
            ->assertOk()
            ->assertJsonPath('data.product.is_active', false)
            ->assertJsonPath('data.product.version', 3);

        // Audit logs recorded for create, update, and status change
        $audits = AuditLog::query()
            ->where('target_type', 'product')
            ->where('entity_id', $productId)
            ->orderBy('id')
            ->get();

        $this->assertCount(3, $audits);
        $this->assertSame(['product.created', 'product.updated', 'product.status_updated'], $audits->pluck('action')->all());
        $this->assertSame($admin->id, $audits[0]->actor_id);
        $this->assertSame('45000.50', $audits[1]->changes['before']['selling_price_piece']);
        $this->assertSame('47500.25', $audits[1]->changes['after']['selling_price_piece']);
        $this->assertTrue($audits[2]->changes['before']['is_active']);
        $this->assertFalse($audits[2]->changes['after']['is_active']);
    }

    public function test_sales_cannot_modify_products_or_view_inactive_products(): void
    {
        [, $adminToken] = $this->createAdminToken();
        [, $salesToken] = $this->createSalesToken();

        $active = Product::query()->create([
            'item_code' => 'KT-ACT',
            'name' => 'Boneka Beruang',
            'normalized_name' => 'boneka beruang',
            'pieces_per_box' => 24,
            'selling_price_piece' => '25000.00',
            'selling_price_box' => '580000.00',
            'is_active' => true,
            'version' => 1,
        ]);

        $inactive = Product::query()->create([
            'item_code' => 'KT-OFF',
            'name' => 'Mainan Nonaktif',
            'normalized_name' => 'mainan nonaktif',
            'pieces_per_box' => 10,
            'selling_price_piece' => '10000.00',
            'selling_price_box' => '95000.00',
            'is_active' => false,
            'version' => 1,
        ]);

        // Sales cannot create/update/toggle
        $this->withToken($salesToken)
            ->postJson('/api/v1/admin/products', [
                'item_code' => 'KT-NEW',
                'name' => 'Blocked',
                'pieces_per_box' => 6,
                'selling_price_piece' => '1000',
                'selling_price_box' => '5500',
            ])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN');

        $this->withToken($salesToken)
            ->patchJson("/api/v1/admin/products/{$active->id}", [
                'version' => 1,
                'name' => 'Blocked Update',
            ])
            ->assertStatus(403);

        $this->withToken($salesToken)
            ->patchJson("/api/v1/admin/products/{$active->id}/status", [
                'version' => 1,
                'is_active' => false,
            ])
            ->assertStatus(403);

        // Sales only sees active products in list (even if requesting is_active=0)
        $this->app['auth']->forgetGuards();
        $salesList = $this->withToken($salesToken)
            ->getJson('/api/v1/products?is_active=0')
            ->assertOk();

        $this->assertSame(1, $salesList->json('data.pagination.total'));
        $this->assertSame('KT-ACT', $salesList->json('data.items.0.item_code'));

        // Sales cannot open inactive product by ID
        $this->withToken($salesToken)
            ->getJson("/api/v1/products/{$inactive->id}")
            ->assertStatus(404);

        // Administrator can view inactive product
        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)
            ->getJson("/api/v1/products/{$inactive->id}")
            ->assertOk()
            ->assertJsonPath('data.product.item_code', 'KT-OFF');
    }

    public function test_case_insensitive_duplicate_item_code_is_rejected_by_validation_and_db_constraint(): void
    {
        [, $adminToken] = $this->createAdminToken();

        Product::query()->create([
            'item_code' => 'KT-DUP-01',
            'name' => 'Lego Set',
            'normalized_name' => 'lego set',
            'pieces_per_box' => 6,
            'selling_price_piece' => '50000.00',
            'selling_price_box' => '290000.00',
            'is_active' => true,
            'version' => 1,
        ]);

        // Even with acknowledge_similar_name=true, duplicate code must fail
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/products', [
                'item_code' => ' kt-dup-01 ',
                'name' => 'Lego Set Baru',
                'pieces_per_box' => 6,
                'selling_price_piece' => '50000.00',
                'selling_price_box' => '290000.00',
                'acknowledge_similar_name' => true,
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');

        // Direct DB insert with duplicate item_code is rejected by unique constraint
        $this->expectException(QueryException::class);
        Product::query()->create([
            'item_code' => 'KT-DUP-01',
            'name' => 'Direct DB Duplicate',
            'normalized_name' => 'direct db duplicate',
            'pieces_per_box' => 6,
            'selling_price_piece' => '50000.00',
            'selling_price_box' => '290000.00',
            'is_active' => true,
            'version' => 1,
        ]);
    }

    public function test_similar_name_requires_confirmation_and_excludes_self_on_update(): void
    {
        [, $adminToken] = $this->createAdminToken();

        $existing = Product::query()->create([
            'item_code' => 'KT-SIM-01',
            'name' => 'Puzzle Kayu Hewan',
            'normalized_name' => 'puzzle kayu hewan',
            'pieces_per_box' => 20,
            'selling_price_piece' => '15000.00',
            'selling_price_box' => '280000.00',
            'is_active' => true,
            'version' => 1,
        ]);

        // Creating similar name without acknowledgement returns candidates
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/products', [
                'item_code' => 'KT-SIM-02',
                'name' => 'Puzzle Kayu Hewan Laut',
                'pieces_per_box' => 20,
                'selling_price_piece' => '16000.00',
                'selling_price_box' => '300000.00',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'SIMILAR_NAME_CONFIRMATION_REQUIRED')
            ->assertJsonPath('error.details.candidates.0.item_code', 'KT-SIM-01');

        // With acknowledge_similar_name=true it succeeds
        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/products', [
                'item_code' => 'KT-SIM-02',
                'name' => 'Puzzle Kayu Hewan Laut',
                'pieces_per_box' => 20,
                'selling_price_piece' => '16000.00',
                'selling_price_box' => '300000.00',
                'acknowledge_similar_name' => true,
            ])
            ->assertStatus(201);

        // Updating existing product's price without changing name does not trigger self-conflict
        $this->withToken($adminToken)
            ->patchJson("/api/v1/admin/products/{$existing->id}", [
                'version' => 1,
                'name' => 'Puzzle Kayu Hewan',
                'selling_price_piece' => '15500.00',
            ])
            ->assertOk()
            ->assertJsonPath('data.product.version', 2);

        // Candidate endpoint excludes self when exclude_id is provided
        $this->withToken($adminToken)
            ->getJson("/api/v1/admin/products/similar-candidates?name=Puzzle%20Kayu%20Hewan&exclude_id={$existing->id}")
            ->assertOk()
            ->assertJsonMissing(['id' => $existing->id]);
    }

    public function test_pieces_per_box_must_be_positive_integer_and_price_precision_is_preserved(): void
    {
        [, $adminToken] = $this->createAdminToken();

        foreach ([0, -3, 12.5, '12.5'] as $invalidPieces) {
            $this->withToken($adminToken)
                ->postJson('/api/v1/admin/products', [
                    'item_code' => 'KT-INV-'.uniqid(),
                    'name' => 'Invalid Pieces',
                    'pieces_per_box' => $invalidPieces,
                    'selling_price_piece' => '1000.00',
                    'selling_price_box' => '10000.00',
                ])
                ->assertStatus(422)
                ->assertJsonPath('error.code', 'VALIDATION_ERROR');
        }

        // Precision test with large 12-digit + 2 decimal digits
        $res = $this->withToken($adminToken)
            ->postJson('/api/v1/admin/products', [
                'item_code' => 'KT-PREC-01',
                'name' => 'Presisi Harga',
                'pieces_per_box' => 10,
                'selling_price_piece' => '123456789012.34',
                'selling_price_box' => '999999999999.99',
            ])
            ->assertStatus(201);

        $this->assertSame('123456789012.34', $res->json('data.product.selling_price_piece'));
        $this->assertSame('999999999999.99', $res->json('data.product.selling_price_box'));
    }

    public function test_pagination_search_priority_filter_and_sort_whitelist(): void
    {
        [, $adminToken] = $this->createAdminToken();

        Product::query()->create([
            'item_code' => 'TOY-100',
            'name' => 'Bola Basket',
            'normalized_name' => 'bola basket',
            'pieces_per_box' => 10,
            'selling_price_piece' => '30000.00',
            'selling_price_box' => '290000.00',
            'is_active' => true,
            'version' => 1,
        ]);

        Product::query()->create([
            'item_code' => 'TOY-10',
            'name' => 'Bola Kaki',
            'normalized_name' => 'bola kaki',
            'pieces_per_box' => 10,
            'selling_price_piece' => '35000.00',
            'selling_price_box' => '340000.00',
            'is_active' => true,
            'version' => 1,
        ]);

        Product::query()->create([
            'item_code' => 'OTHER-1',
            'name' => 'Kartu TOY-10 Koleksi',
            'normalized_name' => 'kartu toy 10 koleksi',
            'pieces_per_box' => 50,
            'selling_price_piece' => '5000.00',
            'selling_price_box' => '240000.00',
            'is_active' => true,
            'version' => 1,
        ]);

        // Search "TOY-10" prioritizes exact code TOY-10, then prefix TOY-100, then name match OTHER-1
        $searchRes = $this->withToken($adminToken)
            ->getJson('/api/v1/products?search=TOY-10&per_page=2')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 3)
            ->assertJsonPath('data.pagination.per_page', 2)
            ->assertJsonPath('data.pagination.last_page', 2);

        $this->assertSame(['TOY-10', 'TOY-100'], array_column($searchRes->json('data.items'), 'item_code'));

        // Invalid sort_by rejected
        $this->withToken($adminToken)
            ->getJson('/api/v1/products?sort_by=normalized_name')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');
    }

    public function test_optimistic_concurrency_rejects_stale_version_without_overwriting(): void
    {
        [, $adminToken] = $this->createAdminToken();

        $product = Product::query()->create([
            'item_code' => 'KT-CONC-01',
            'name' => 'Robot Transformer',
            'normalized_name' => 'robot transformer',
            'pieces_per_box' => 8,
            'selling_price_piece' => '75000.00',
            'selling_price_box' => '580000.00',
            'is_active' => true,
            'version' => 1,
        ]);

        // Admin A updates with version 1 -> becomes version 2
        $this->withToken($adminToken)
            ->patchJson("/api/v1/admin/products/{$product->id}", [
                'version' => 1,
                'selling_price_piece' => '80000.00',
            ])
            ->assertOk()
            ->assertJsonPath('data.product.version', 2);

        // Admin B tries to update with stale version 1 -> rejected 409 VERSION_CONFLICT
        $this->withToken($adminToken)
            ->patchJson("/api/v1/admin/products/{$product->id}", [
                'version' => 1,
                'selling_price_piece' => '70000.00',
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'VERSION_CONFLICT')
            ->assertJsonPath('error.details.current_version', 2);

        $this->assertSame('80000.00', (string) $product->fresh()->selling_price_piece);
    }

    public function test_product_endpoints_reject_unauthenticated_and_second_sales_login(): void
    {
        $this->getJson('/api/v1/products')->assertStatus(401);

        $sales = User::factory()->sales()->create([
            'username' => 'sales_prod_session',
            'password' => Hash::make('SecretPass123!'),
        ]);

        $login1 = $this->postJson('/api/v1/auth/mobile/login', [
            'username' => 'sales_prod_session',
            'password' => 'SecretPass123!',
        ])->assertOk();
        $token1 = (string) $login1->json('data.token');

        // Login kedua ditolak; sesi pertama tetap aktif.
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/mobile/login', [
            'username' => 'sales_prod_session',
            'password' => 'SecretPass123!',
        ])->assertStatus(409)
            ->assertJsonPath('error.code', 'SALES_ALREADY_LOGGED_IN');

        $this->app['auth']->forgetGuards();
        $this->withToken($token1)
            ->getJson('/api/v1/products')
            ->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withToken($token1)->postJson('/api/v1/auth/logout')->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withToken($token1)
            ->getJson('/api/v1/products')
            ->assertStatus(401);
    }
}
