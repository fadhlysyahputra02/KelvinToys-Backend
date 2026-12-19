<?php

namespace Tests\Feature\Api\V1;

use App\Models\AuditLog;
use App\Models\Order;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DeleteSalesUserTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private User $admin;

    private string $adminToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = Store::query()->orderBy('id')->firstOrFail();
        $this->admin = User::factory()->administrator()->inStore($this->store)->create();
        $this->adminToken = $this->admin->createToken('admin-device')->plainTextToken;
    }

    private function asAdmin(): static
    {
        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $this->defaultCookies = [];
        $this->flushSession();

        return $this->withToken($this->adminToken);
    }

    public function test_sales_without_history_is_deleted_permanently(): void
    {
        $sales = User::factory()->sales()->inStore($this->store)->create([
            'name' => 'Budi Sales',
            'username' => 'budi_sales',
        ]);
        $sales->createToken('sales-phone');

        // Audit sales.created (target) tidak boleh menghalangi hapus permanen.
        AuditLog::query()->create([
            'store_id' => $this->store->id,
            'actor_id' => $this->admin->id,
            'target_id' => $sales->id,
            'action' => 'sales.created',
            'changes' => ['after' => ['username' => 'budi_sales']],
        ]);

        $this->asAdmin()
            ->deleteJson("/api/v1/admin/sales/{$sales->id}")
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.result', 'deleted')
            ->assertJsonPath('data.deleted', true)
            ->assertJsonPath('data.deactivated', false)
            ->assertJsonPath('data.has_history', false)
            ->assertJsonPath('data.user.username', 'budi_sales')
            ->assertJsonPath('data.message', 'Akun sales "Budi Sales" (budi_sales) berhasil dihapus permanen.');

        $this->assertDatabaseMissing('users', ['id' => $sales->id]);
        $this->assertDatabaseMissing('personal_access_tokens', [
            'tokenable_id' => $sales->id,
        ]);

        // Audit penghapusan tetap terlacak walau user sudah tidak ada.
        $audit = AuditLog::query()
            ->where('action', 'sales.deleted')
            ->where('entity_id', $sales->id)
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame($this->admin->id, $audit->actor_id);
        $this->assertSame('budi_sales', $audit->changes['before']['username']);
    }

    public function test_sales_with_order_history_is_deactivated_and_sessions_revoked(): void
    {
        $sales = User::factory()->sales()->inStore($this->store)->create([
            'name' => 'Siti Sales',
            'username' => 'siti_sales',
            'auth_version' => 3,
        ]);
        $salesToken = $sales->createToken('sales-phone')->plainTextToken;

        Order::query()->create([
            'store_id' => $this->store->id,
            'order_number' => 'ORD-DELETE-SALES-1',
            'status' => Order::STATUS_DRAFT,
            'owner_id' => $sales->id,
            'customer_type' => Order::CUSTOMER_TYPE_MANUAL,
            'customer_name_snapshot' => 'Pelanggan Manual',
        ]);

        $this->asAdmin()
            ->deleteJson("/api/v1/admin/sales/{$sales->id}")
            ->assertOk()
            ->assertJsonPath('data.result', 'deactivated')
            ->assertJsonPath('data.deleted', false)
            ->assertJsonPath('data.deactivated', true)
            ->assertJsonPath('data.has_history', true)
            ->assertJsonPath('data.user.is_active', false)
            ->assertJsonPath(
                'data.message',
                'Akun sales "Siti Sales" (siti_sales) tidak dihapus permanen karena sudah memiliki riwayat transaksi/pesanan. Akun telah dinonaktifkan dan seluruh sesi aktifnya dicabut agar riwayat tetap utuh.'
            );

        $fresh = User::query()->findOrFail($sales->id);
        $this->assertFalse((bool) $fresh->is_active);
        $this->assertSame(4, (int) $fresh->auth_version);
        $this->assertDatabaseMissing('personal_access_tokens', [
            'tokenable_id' => $sales->id,
        ]);
        // Riwayat pesanan tetap utuh dan masih menunjuk ke akun tersebut.
        $this->assertDatabaseHas('orders', [
            'order_number' => 'ORD-DELETE-SALES-1',
            'owner_id' => $sales->id,
        ]);

        // Token lama tidak bisa dipakai lagi.
        $this->app['auth']->forgetGuards();
        $this->withToken($salesToken)
            ->getJson('/api/v1/auth/me')
            ->assertStatus(401);

        // Keluar dari daftar aktif, tetap terlihat di daftar nonaktif.
        $this->asAdmin()
            ->getJson('/api/v1/admin/sales?is_active=1')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 0);
        $this->asAdmin()
            ->getJson('/api/v1/admin/sales?is_active=0')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.username', 'siti_sales');

        $audit = AuditLog::query()
            ->where('action', 'sales.deactivated_on_delete')
            ->where('target_id', $sales->id)
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame($this->admin->id, $audit->actor_id);
        $this->assertTrue($audit->changes['has_history']);
        $this->assertTrue($audit->changes['sessions_revoked']);
    }

    public function test_sales_with_only_idempotency_history_is_not_hard_deleted(): void
    {
        $sales = User::factory()->sales()->inStore($this->store)->create();

        DB::table('idempotency_keys')->insert([
            'store_id' => $this->store->id,
            'actor_id' => $sales->id,
            'operation' => 'orders.create',
            'idempotency_key' => 'delete-sales-test-key',
            'payload_hash' => str_repeat('a', 64),
            'resource_type' => 'order',
            'resource_id' => 1,
            'created_at' => now(),
        ]);

        $this->asAdmin()
            ->deleteJson("/api/v1/admin/sales/{$sales->id}")
            ->assertOk()
            ->assertJsonPath('data.result', 'deactivated');

        $this->assertDatabaseHas('users', ['id' => $sales->id, 'is_active' => false]);
    }

    public function test_sales_from_other_store_returns_404_and_is_untouched(): void
    {
        $otherStore = Store::query()->create(['name' => 'Toko Lain', 'is_active' => true]);
        $otherSales = User::factory()->sales()->inStore($otherStore)->create();

        $this->asAdmin()
            ->deleteJson("/api/v1/admin/sales/{$otherSales->id}")
            ->assertNotFound();

        $fresh = User::query()->findOrFail($otherSales->id);
        $this->assertTrue((bool) $fresh->is_active);
        $this->assertSame(0, AuditLog::query()->where('entity_id', $otherSales->id)->count());
    }

    public function test_administrator_and_self_cannot_be_deleted(): void
    {
        $otherAdmin = User::factory()->administrator()->inStore($this->store)->create();

        // Administrator lain di toko yang sama: tidak ditemukan sebagai sales.
        $this->asAdmin()
            ->deleteJson("/api/v1/admin/sales/{$otherAdmin->id}")
            ->assertNotFound();

        // Diri sendiri.
        $this->asAdmin()
            ->deleteJson("/api/v1/admin/sales/{$this->admin->id}")
            ->assertNotFound();

        $this->assertDatabaseHas('users', ['id' => $otherAdmin->id, 'is_active' => true]);
        $this->assertDatabaseHas('users', ['id' => $this->admin->id, 'is_active' => true]);
    }

    public function test_sales_cannot_delete_sales_users(): void
    {
        $sales = User::factory()->sales()->inStore($this->store)->create();
        $target = User::factory()->sales()->inStore($this->store)->create();
        $salesToken = $sales->createToken('sales-phone')->plainTextToken;

        $this->app['auth']->forgetGuards();
        $this->withToken($salesToken)
            ->deleteJson("/api/v1/admin/sales/{$target->id}")
            ->assertStatus(403);

        $this->assertDatabaseHas('users', ['id' => $target->id, 'is_active' => true]);
    }
}
