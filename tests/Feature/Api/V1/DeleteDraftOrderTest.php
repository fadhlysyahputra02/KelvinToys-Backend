<?php

namespace Tests\Feature\Api\V1;

use App\Models\AuditLog;
use App\Models\Order;
use App\Models\Product;
use App\Models\StockHold;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeleteDraftOrderTest extends TestCase
{
    use RefreshDatabase;

    private function createProduct(array $overrides = []): Product
    {
        $product = new Product();
        $product->forceFill(array_merge([
            'item_code' => 'KT-DEL-'.strtoupper(substr(uniqid(), -5)),
            'name' => 'Mainan Draft',
            'normalized_name' => 'mainan draft',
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

    private function createDraft(string $token, string $key, ?Product $product = null, int $qty = 4): int
    {
        $payload = ['idempotency_key' => $key, 'customer_name' => 'Pembeli Draft'];
        if ($product !== null) {
            $payload['items'] = [
                ['product_id' => $product->id, 'input_quantity' => $qty, 'input_unit' => 'pcs'],
            ];
        }

        $response = $this->withToken($token)
            ->postJson('/api/v1/orders', $payload)
            ->assertStatus(201)
            ->assertJsonPath('data.order.status', 'draft');

        return (int) $response->json('data.order.id');
    }

    public function test_sales_owner_deletes_own_draft_hold_released_stock_unchanged_and_audit_logged(): void
    {
        $sales = User::factory()->sales()->create(['name' => 'Sales Pemilik', 'username' => 'salespemilik']);
        $token = $sales->createToken('s1')->plainTextToken;
        $product = $this->createProduct(['item_code' => 'KT-DEL-01', 'sellable_stock' => 10]);

        $orderId = $this->createDraft($token, 'del-draft-001');
        $this->withToken($token)
            ->putJson("/api/v1/orders/{$orderId}/hold-line", [
                'idempotency_key' => 'del-hold-001',
                'version' => 1,
                'product_id' => $product->id,
                'input_quantity' => 4,
                'input_unit' => 'pcs',
            ])
            ->assertOk()
            ->assertJsonPath('data.hold.held_pieces', 4);
        $this->assertSame(6, $product->fresh()->availableStock());

        $orderNumber = Order::query()->findOrFail($orderId)->order_number;

        $this->withToken($token)
            ->deleteJson("/api/v1/orders/{$orderId}")
            ->assertOk()
            ->assertJsonPath('data.deleted', true)
            ->assertJsonPath('data.order_id', $orderId)
            ->assertJsonPath('data.order_number', $orderNumber);

        // Draft hilang dari daftar/detail dan tidak bisa dikonfirmasi.
        $this->assertNull(Order::query()->find($orderId));
        $this->assertNotNull(Order::withTrashed()->find($orderId)?->deleted_at);
        $this->withToken($token)->getJson("/api/v1/orders/{$orderId}")->assertStatus(404);
        $this->withToken($token)
            ->postJson("/api/v1/orders/{$orderId}/confirm", [
                'idempotency_key' => 'del-confirm-001',
                'version' => 3,
            ])
            ->assertStatus(404);

        // Hold dilepas, stok fisik tidak berkurang, tersedia kembali penuh.
        $this->assertSame(0, StockHold::query()->where('order_id', $orderId)->where('status', StockHold::STATUS_ACTIVE)->count());
        $this->assertSame('draft_deleted', StockHold::query()->where('order_id', $orderId)->firstOrFail()->release_reason);
        $product->refresh();
        $this->assertSame(10, $product->sellable_stock);
        $this->assertSame(0, $product->reserved_stock);
        $this->assertSame(10, $product->availableStock());

        // Audit log: siapa, kapan, nomor draft.
        $audit = AuditLog::query()->where('action', 'order.draft_deleted')->where('entity_id', $orderId)->firstOrFail();
        $this->assertSame($sales->id, $audit->actor_id);
        $this->assertSame($orderNumber, $audit->changes['order_number']);
        $this->assertSame('salespemilik', $audit->changes['deleted_by_username']);
        $this->assertNotEmpty($audit->changes['deleted_at']);
        $this->assertSame(4, $audit->changes['released_holds'][0]['released_pieces']);
    }

    public function test_other_sales_cannot_delete_and_confirmed_or_finalized_cannot_be_deleted(): void
    {
        $sales1 = User::factory()->sales()->create();
        $sales2 = User::factory()->sales()->create();
        $admin = User::factory()->administrator()->create();
        $token1 = $sales1->createToken('s1')->plainTextToken;
        $token2 = $sales2->createToken('s2')->plainTextToken;
        $adminToken = $admin->createToken('a1')->plainTextToken;
        $product = $this->createProduct(['item_code' => 'KT-DEL-02', 'sellable_stock' => 20]);

        $draftId = $this->createDraft($token1, 'del-draft-002', $product, 3);

        $this->app['auth']->forgetGuards();
        $this->withToken($token2)
            ->deleteJson("/api/v1/orders/{$draftId}")
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN');
        $this->assertNotNull(Order::query()->find($draftId));

        // Konfirmasi dulu, lalu hapus harus ditolak sales maupun admin.
        $this->app['auth']->forgetGuards();
        $this->withToken($token1)
            ->postJson("/api/v1/orders/{$draftId}/confirm", [
                'idempotency_key' => 'del-confirm-002',
                'version' => 1,
            ])
            ->assertOk()
            ->assertJsonPath('data.order.status', 'confirmed');

        $this->withToken($token1)
            ->deleteJson("/api/v1/orders/{$draftId}")
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_ORDER_STATUS');

        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)
            ->deleteJson("/api/v1/admin/orders/{$draftId}")
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_ORDER_STATUS');

        Order::query()->where('id', $draftId)->update(['status' => Order::STATUS_FINALIZED]);
        $this->withToken($adminToken)
            ->deleteJson("/api/v1/admin/orders/{$draftId}")
            ->assertStatus(422);
        $this->assertNotNull(Order::query()->find($draftId));
    }

    public function test_admin_deletes_draft_in_own_store_but_not_other_store(): void
    {
        $sales = User::factory()->sales()->create();
        $admin = User::factory()->administrator()->create();
        $token = $sales->createToken('s1')->plainTextToken;
        $adminToken = $admin->createToken('a1')->plainTextToken;

        $draftId = $this->createDraft($token, 'del-draft-003');

        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)
            ->deleteJson("/api/v1/admin/orders/{$draftId}")
            ->assertOk()
            ->assertJsonPath('data.deleted', true);
        $this->assertNull(Order::query()->find($draftId));

        // Draft toko lain tidak terlihat admin toko ini.
        $storeB = Store::query()->create(['name' => 'Toko B', 'is_active' => true]);
        $salesB = User::factory()->sales()->create(['store_id' => $storeB->id]);
        $tokenB = $salesB->createToken('sb')->plainTextToken;
        $this->app['auth']->forgetGuards();
        $draftBId = $this->createDraft($tokenB, 'del-draft-004');

        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)
            ->deleteJson("/api/v1/admin/orders/{$draftBId}")
            ->assertStatus(404);
        $this->app['auth']->forgetGuards();
        $this->withToken($token)
            ->deleteJson("/api/v1/orders/{$draftBId}")
            ->assertStatus(404);

        $this->app['auth']->forgetGuards();
        $this->withToken($tokenB)->getJson("/api/v1/orders/{$draftBId}")->assertOk();
    }
}
